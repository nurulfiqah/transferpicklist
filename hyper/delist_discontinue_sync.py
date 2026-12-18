"""
MinMax Delist + Discontinue sync — Python version of ../../minmax/minmax_delist_sync.php and
minmax_discontinue_sync.php. Writes exactly the same data:

  minmax_sku_exclusion  (item_code, item_description, item_status, source, timestamp)
      — full replace per source ('delist' / 'discontinue')
  minmax_sync_status    (one row per sync_name: total_rows, status, last_sync, error_msg)

Used by:
  - hyper/after_auto_generate.bat — runs right AFTER auto-generate has really generated a pick
    list (called at the end of past3m_sync.bat, sync_group_a.bat and sync_group_b.bat), so the
    list is fresh for the NEXT month's pick list (these items are never returned to the warehouse);
  - the "Sync Now" buttons on transferpicklist_sync_status.php
    (through transferpicklist_minmax_sync.php).

Differences from the PHP version (improvements only):
  - DELETE + INSERT run in ONE transaction: if anything fails, the previous list stays
    (the PHP version could leave the list empty);
  - the raw CSV is saved to the CSV Archive through csv_archive.py like every other sync.

Shares the MinMax lock files (minmax/logs/minmax_<source>_sync.lock, 30-minute stale rule), so
this never runs at the same time as the MinMax page's own sync, and Sync Status shows "Running…".

Usage:
  python delist_discontinue_sync.py                       (both)
  python delist_discontinue_sync.py --only delist
  python delist_discontinue_sync.py --only discontinue
Exit code 1 if a sync failed (the .bat files ignore it).
Log: transferpicklist/logs/delist_discontinue_sync.log
"""

import argparse
import csv
import logging
import re
import sys
import time
from datetime import datetime
from pathlib import Path

import pymysql
import requests

from csv_archive import save_raw
from db_config import TABLEAU_API_USER, TABLEAU_API_PASS
from db_config import DB_ENV, DB_HOST, DB_PORT, DB_USER, DB_PASS, DB_NAME

TABLEAU_SERVER = "https://tableaualpro.qragoracloud.com"
API_VERSION = "3.1"
CA_CERT_PATH = None  # None = system trust store (same as the other Python syncs)

# Same views as the MinMax PHP syncs (workbook ProcurementMinMaxAdjustmentDelistDiscontinueMasterList)
SOURCES = {
    "delist":      {"label": "Delist",      "view_id": "28767ca5-fad7-4c08-ae0a-efab9b325076", "default_status": "DELIST"},
    "discontinue": {"label": "Discontinue", "view_id": "d5f4156a-3b8e-40c8-bad6-dab289ba8fec", "default_status": "Discontinue"},
}

BATCH_SIZE = 500
MAX_RETRIES = 3          # same as the PHP: 3 retries, waiting 5s, 10s, 15s
FETCH_TIMEOUT = 120
LOCK_STALE_SECONDS = 1800  # same 30-minute rule as the MinMax syncs

BASE_DIR = Path(__file__).resolve().parent.parent            # transferpicklist/
MINMAX_LOG_DIR = BASE_DIR.parent / "minmax" / "logs"          # shared lock files
LOG_DIR = BASE_DIR / "logs"
LOG_DIR.mkdir(parents=True, exist_ok=True)

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s %(message)s",
    handlers=[logging.FileHandler(str(LOG_DIR / "delist_discontinue_sync.log"), encoding="utf-8"),
              logging.StreamHandler(sys.stdout)],
)
log = logging.getLogger("delist_discontinue")


def tableau_auth():
    url = f"{TABLEAU_SERVER}/api/{API_VERSION}/auth/signin"
    payload = {"credentials": {"name": TABLEAU_API_USER, "password": TABLEAU_API_PASS, "site": {"contentUrl": ""}}}
    resp = requests.post(url, json=payload, headers={"Accept": "application/json"},
                         verify=CA_CERT_PATH or True, timeout=60)
    creds = resp.json().get("credentials")
    if not creds or "token" not in creds:
        raise RuntimeError(f"Tableau auth failed: {resp.text[:300]}")
    return creds["token"], creds["site"]["id"]


def fetch_csv(view_id, token, site_id):
    url = f"{TABLEAU_SERVER}/api/{API_VERSION}/sites/{site_id}/views/{view_id}/data"
    resp = requests.get(url, headers={"X-Tableau-Auth": token}, verify=CA_CERT_PATH or True, timeout=FETCH_TIMEOUT)
    resp.encoding = "utf-8"
    return resp.text


_CTRL_RE = re.compile(r"[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]")


def clean(val):
    """Same as cleanDL() in the PHP: non-breaking space -> space, trim, drop control characters."""
    return _CTRL_RE.sub("", (val or "").replace("\xa0", " ").strip()).strip()


def parse_rows(csv_text, default_status):
    """Same column detection and row rules as the PHP sync. Returns (rows, error_message)."""
    text = csv_text.lstrip("﻿").replace("\r\n", "\n").replace("\r", "\n").strip()
    lines = text.split("\n")
    if len(lines) < 2:
        return None, "No data returned from Tableau."
    hdr = next(csv.reader([lines[0]]))
    item_col = desc_col = status_col = None
    for i, col in enumerate(hdr):
        cl = col.strip().lower()
        if item_col is None and "item code" in cl:
            item_col = i
        if desc_col is None and "item description" in cl:
            desc_col = i
        if status_col is None and ("item position" in cl or "item status" in cl):
            status_col = i
    if item_col is None:
        return None, "Cannot detect Item Code column. Headers: " + ", ".join(hdr)
    rows = []
    for line in lines[1:]:
        if not line.strip():
            continue
        row = next(csv.reader([line]))
        if len(row) != len(hdr):
            continue  # same as the PHP: skip malformed lines
        item_code = clean(row[item_col])
        if not item_code:
            continue
        rows.append((item_code,
                     clean(row[desc_col]) if desc_col is not None else "",
                     clean(row[status_col]) if status_col is not None else default_status))
    return rows, None


def set_status(conn, name, total, ok, error_msg, ts):
    with conn.cursor() as cur:
        cur.execute(
            """INSERT INTO minmax_sync_status (sync_name, total_rows, status, last_sync, error_msg, timestamp)
               VALUES (%s, %s, %s, %s, %s, %s)
               ON DUPLICATE KEY UPDATE total_rows = VALUES(total_rows), status = VALUES(status),
                   last_sync = VALUES(last_sync), error_msg = VALUES(error_msg), timestamp = VALUES(timestamp)""",
            (name, total, 1 if ok else 0, ts, (error_msg or None) and error_msg[:500], ts))
    conn.commit()


def take_lock(name):
    """Returns the lock path, or None if a sync of this list is already running."""
    MINMAX_LOG_DIR.mkdir(parents=True, exist_ok=True)
    lock = MINMAX_LOG_DIR / f"minmax_{name}_sync.lock"
    if lock.exists():
        age = time.time() - lock.stat().st_mtime
        if age < LOCK_STALE_SECONDS:
            return None
        log.info(f"[{name}] Stale lock removed ({round(age / 60)} min old) - previous sync may have crashed.")
    lock.write_text(datetime.now().strftime("%Y-%m-%d %H:%M:%S"))
    return lock


def sync_one(name, auth):
    src = SOURCES[name]
    label = src["label"]
    ts = datetime.now().strftime("%Y-%m-%d %H:%M:%S")
    lock = take_lock(name)
    if lock is None:
        log.info(f"[{label}] FAILED - sync already running (lock file in minmax/logs). Try again later.")
        return False
    conn = None
    try:
        conn = pymysql.connect(host=DB_HOST, port=DB_PORT, user=DB_USER, password=DB_PASS,
                               database=DB_NAME, charset="utf8mb4", autocommit=False)

        # Fetch with retry (re-authenticating each time), like the PHP
        csv_text, last_err = None, ""
        for attempt in range(MAX_RETRIES + 1):
            if attempt > 0:
                wait = attempt * 5
                log.info(f"[{label}] Retry {attempt}/{MAX_RETRIES} - waiting {wait}s...")
                time.sleep(wait)
                auth[0], auth[1] = tableau_auth()
            try:
                text = fetch_csv(src["view_id"], auth[0], auth[1])
            except requests.RequestException as e:
                last_err = str(e)
                continue
            if text and "<error" in text:
                m = re.search(r"<summary>(.*?)</summary>", text)
                last_err = m.group(1) if m else "Tableau returned an error"
                continue
            csv_text = text
            break
        if csv_text is None:
            msg = f"Failed after {MAX_RETRIES} retries: {last_err}"
            set_status(conn, name, 0, False, msg, ts)
            log.info(f"[{label}] FAILED - {msg}")
            return False

        save_raw(name, name, csv_text)  # CSV Archive: csv_archive/<name>/<YYYYMMDD>/<name>.csv

        rows, err = parse_rows(csv_text, src["default_status"])
        if err:
            set_status(conn, name, 0, False, err, ts)
            log.info(f"[{label}] FAILED - {err}")
            return False

        # Full replace for this source, in one transaction
        with conn.cursor() as cur:
            cur.execute("DELETE FROM minmax_sku_exclusion WHERE source = %s", (name,))
            saved = 0
            for i in range(0, len(rows), BATCH_SIZE):
                batch = rows[i:i + BATCH_SIZE]
                cur.executemany(
                    "INSERT INTO minmax_sku_exclusion (item_code, item_description, item_status, source, timestamp) "
                    "VALUES (%s, %s, %s, %s, %s)",
                    [(code, desc, status, name, ts) for code, desc, status in batch])
                saved += len(batch)
        conn.commit()
        set_status(conn, name, saved, True, None, ts)
        log.info(f"[{label}] OK - {saved} item(s) synced.")
        return True
    except Exception as e:
        if conn:
            conn.rollback()
            try:
                set_status(conn, name, 0, False, str(e), ts)
            except Exception:
                pass
        log.info(f"[{label}] FAILED - {e}  (previous list kept)")
        return False
    finally:
        if conn:
            conn.close()
        try:
            lock.unlink()
        except OSError:
            pass


def main():
    ap = argparse.ArgumentParser(description="MinMax Delist + Discontinue sync")
    ap.add_argument("--only", choices=sorted(SOURCES), help="sync just one list")
    args = ap.parse_args()
    names = [args.only] if args.only else list(SOURCES)

    log.info("=" * 50)
    log.info(f"MinMax {' + '.join(SOURCES[n]['label'] for n in names)} sync (Python) - DB: {DB_ENV}")
    try:
        token, site_id = tableau_auth()
    except Exception as e:
        log.info(f"FAILED - Tableau login: {e}")
        return 1
    auth = [token, site_id]  # list so a retry can refresh it for the next list too
    failed = sum(0 if sync_one(n, auth) else 1 for n in names)
    log.info("DONE" if failed == 0 else f"DONE with {failed} failure(s)")
    log.info("=" * 50)
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
