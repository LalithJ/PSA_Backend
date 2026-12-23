"""Email/phone enrichment worker for `email_scraper_jobs`.

The worker polls the job table directly and fills `people.email` /
`people.phone`. Credits are NOT handled here: the Laravel reconciler
(`email-scraper:reconcile`) captures or releases the reveal hold based on the
job status this worker writes.

Secrets are read from the environment. Never hardcode credentials here.
"""

import json
import os
import random
import threading
import time
from datetime import datetime

import mysql.connector
import requests

PROSPEO_API_KEY = os.environ.get("PROSPEO_API_KEY", "")
ANY_SITE_ACCESS_TOKEN = os.environ.get("ANY_SITE_ACCESS_TOKEN", "")

# requests timeout = (connect, read) in seconds. Without a read timeout a
# hanging provider blocks the single worker forever.
PROVIDER_CONNECT_TIMEOUT_SECONDS = int(os.environ.get("PROVIDER_CONNECT_TIMEOUT_SECONDS", "10"))
PROVIDER_READ_TIMEOUT_SECONDS = int(os.environ.get("PROVIDER_READ_TIMEOUT_SECONDS", "120"))
PROVIDER_TIMEOUT = (PROVIDER_CONNECT_TIMEOUT_SECONDS, PROVIDER_READ_TIMEOUT_SECONDS)

# The reconciler times a `processing` job out after max(started_at, updated_at)
# + 10 min. Touching updated_at while the provider call runs keeps that lease
# alive for long calls without extending it for a dead worker.
HEARTBEAT_INTERVAL_SECONDS = float(os.environ.get("HEARTBEAT_INTERVAL_SECONDS", "30"))

# Polling loop: N copies of this script can run at once (the claim is atomic).
# A little jitter keeps them from polling in lockstep.
POLL_INTERVAL_SECONDS = float(os.environ.get("POLL_INTERVAL_SECONDS", "3"))
WORKER_ID = os.environ.get("WORKER_ID", f"worker:{os.getpid()}")

# 429 handling: bounded retry with exponential backoff. The heartbeat thread
# keeps the reconciler's running lease alive while we wait, so the retries stay
# inside the lease instead of tripping the timeout.
PROVIDER_MAX_ATTEMPTS = int(os.environ.get("PROVIDER_MAX_ATTEMPTS", "4"))
PROVIDER_BACKOFF_BASE_SECONDS = float(os.environ.get("PROVIDER_BACKOFF_BASE_SECONDS", "2"))
PROVIDER_BACKOFF_MAX_SECONDS = float(os.environ.get("PROVIDER_BACKOFF_MAX_SECONDS", "60"))

# Per-worker cap on concurrent provider calls (the poll loop is sequential, so
# the effective concurrency is 1; the semaphore enforces the cap for any
# concurrent path and for retries).
MAX_CONCURRENT_PROVIDER_CALLS = int(os.environ.get("MAX_CONCURRENT_PROVIDER_CALLS", "1"))
_PROVIDER_SLOTS = threading.BoundedSemaphore(max(1, MAX_CONCURRENT_PROVIDER_CALLS))

DB_CONFIG = {
    "host": os.environ.get("DB_HOST", "127.0.0.1"),
    "user": os.environ.get("DB_USER", ""),
    "password": os.environ.get("DB_PASSWORD", ""),
    "database": os.environ.get("DB_NAME", "psa_backend"),
    "port": int(os.environ.get("DB_PORT", "3306")),
}


class ProviderError(Exception):
    """A provider call failed in a way that should fail the job."""


def get_db_connection():
    """Safely opens a connection to the database layer."""
    return mysql.connector.connect(**DB_CONFIG)


def call_prospeo_api(linkedin_url, match_type):
    print(f"DEBUG: Calling Prospeo API for URL: {linkedin_url} and type: {match_type}")
    url = "https://api.prospeo.io/enrich-person"
    headers = {"X-KEY": PROSPEO_API_KEY, "Content-Type": "application/json"}
    payload = {
        "data": {"linkedin_url": linkedin_url},
        "enrich_mobile": (match_type == "phone"),
    }

    try:
        response = requests.post(url, json=payload, headers=headers, timeout=PROVIDER_TIMEOUT)
    except requests.Timeout as e:
        raise ProviderError(f"Prospeo timeout after {PROVIDER_READ_TIMEOUT_SECONDS}s: {e}")
    except requests.RequestException as e:
        raise ProviderError(f"Prospeo request failed: {e}")

    try:
        data = response.json()
    except ValueError as e:
        raise ProviderError(f"Prospeo returned non-JSON (HTTP {response.status_code}): {e}")

    if data.get("error") is False:
        person = data.get("person", {})
        target_obj = person.get("email") if match_type == "email" else person.get("mobile")
        if target_obj and target_obj.get("revealed") is True:
            contact_value = target_obj.get("email") if match_type == "email" else target_obj.get("mobile")
            return [contact_value]
        status = target_obj.get("status", "NOT_AVAILABLE") if target_obj else "NOT_AVAILABLE"
        print(f"DEBUG: Profile exists, but {match_type} is {status} for {linkedin_url}")
        return None

    error_code = data.get("error_code")
    print(f"API Error Detected: {error_code or 'Unknown Error'}")
    if error_code == "NO_MATCH":
        return None
    if error_code == "INSUFFICIENT_CREDITS":
        raise ProviderError("Prospeo: INSUFFICIENT_CREDITS")
    if error_code == "RATE_LIMITED":
        raise ProviderError("Prospeo: RATE_LIMITED")
    raise ProviderError(f"Prospeo error: {error_code or 'unknown'}")


def _retry_delay(attempt, retry_after=None):
    delay = min(PROVIDER_BACKOFF_MAX_SECONDS, PROVIDER_BACKOFF_BASE_SECONDS * (2 ** (attempt - 1)))
    if retry_after:
        try:
            delay = max(delay, min(PROVIDER_BACKOFF_MAX_SECONDS, float(retry_after)))
        except (TypeError, ValueError):
            pass
    return delay


def fetch_emails_from_anysite(linkedin_url):
    print(f"DEBUG: Calling Anysite API for URL: {linkedin_url}")
    url = "https://api.anysite.io/api/linkedin/user/email"
    headers = {
        "access-token": ANY_SITE_ACCESS_TOKEN,
        "Content-Type": "application/json",
    }
    payload = {
        "profile": linkedin_url,
        "timeout": 300,
    }

    response = None
    for attempt in range(1, PROVIDER_MAX_ATTEMPTS + 1):
        with _PROVIDER_SLOTS:
            try:
                response = requests.post(url, json=payload, headers=headers, timeout=PROVIDER_TIMEOUT)
            except requests.Timeout as e:
                raise ProviderError(f"Anysite timeout after {PROVIDER_READ_TIMEOUT_SECONDS}s: {e}")
            except requests.RequestException as e:
                raise ProviderError(f"Anysite request failed: {e}")

        if response.status_code == 429:
            if attempt < PROVIDER_MAX_ATTEMPTS:
                delay = _retry_delay(attempt, response.headers.get("Retry-After"))
                print(f"DEBUG: Anysite rate limited (429), retry {attempt}/{PROVIDER_MAX_ATTEMPTS - 1} in {delay:.1f}s")
                time.sleep(delay)
                continue
            raise ProviderError(f"Anysite rate limited (HTTP 429) after {PROVIDER_MAX_ATTEMPTS} attempts")
        break

    if response.status_code != 200:
        raise ProviderError(f"Anysite HTTP {response.status_code}: {response.text[:200]}")

    try:
        data = response.json()
    except ValueError as e:
        raise ProviderError(f"Anysite returned non-JSON: {e}")

    if isinstance(data, list) and len(data) > 0:
        emails = [item.get("email") for item in data if item.get("email")]
        if emails:
            return emails

    print(f"DEBUG: Profile exists but Anysite has no data for: {linkedin_url}")
    return None


def claim_next_job(cursor, connection, limit=10):
    """Atomically claim one pending job.

    SELECT is only a candidate list. The claim is the conditional UPDATE
    (status='pending' -> 'processing'); only the worker whose UPDATE reports
    rowcount == 1 proceeds, so N workers never run the same job.
    """
    cursor.execute(
        "SELECT id, job_uuid, match_type, search_params FROM email_scraper_jobs "
        "WHERE status = 'pending' ORDER BY id ASC LIMIT %s",
        (limit,),
    )
    candidates = cursor.fetchall()

    for candidate in candidates:
        cursor.execute(
            "UPDATE email_scraper_jobs SET status = 'processing', progress = 50, "
            "started_at = NOW(), updated_at = NOW() "
            "WHERE id = %s AND status = 'pending'",
            (candidate["id"],),
        )
        connection.commit()
        if cursor.rowcount == 1:
            return candidate

    return None


def start_heartbeat(job_id, stop_event, interval=None):
    """Touch `updated_at` while the job is being worked on."""
    interval = HEARTBEAT_INTERVAL_SECONDS if interval is None else interval

    def beat():
        connection = None
        while not stop_event.wait(interval):
            try:
                if connection is None:
                    connection = get_db_connection()
                cursor = connection.cursor()
                cursor.execute(
                    "UPDATE email_scraper_jobs SET updated_at = NOW() "
                    "WHERE id = %s AND status = 'processing'",
                    (job_id,),
                )
                connection.commit()
                cursor.close()
            except Exception as e:
                print(f"Heartbeat error for job {job_id}: {e}")
                try:
                    if connection is not None:
                        connection.close()
                except Exception:
                    pass
                connection = None

    thread = threading.Thread(target=beat, name=f"heartbeat-{job_id}", daemon=True)
    thread.start()
    return thread


def finish_job(connection, cursor, job_id, status, error=None):
    """Close the job row: every exit path writes completed_at; failures write
    error_message. `completed` clears any stale error_message."""
    if status == "completed":
        cursor.execute(
            "UPDATE email_scraper_jobs SET status = 'completed', progress = 100, "
            "completed_at = NOW(), updated_at = NOW(), error_message = NULL WHERE id = %s",
            (job_id,),
        )
    else:
        cursor.execute(
            "UPDATE email_scraper_jobs SET status = 'failed', progress = 100, "
            "completed_at = NOW(), updated_at = NOW(), error_message = %s WHERE id = %s",
            ((error or "unknown error")[:1000], job_id),
        )
    connection.commit()


def process_pending_jobs():
    """Polls database and processes using LinkedIn URL for high accuracy."""
    connection = None
    cursor = None
    job_id = None
    try:
        connection = get_db_connection()
        cursor = connection.cursor(dictionary=True)

        job = claim_next_job(cursor, connection)

        if not job:
            return

        job_id, job_uuid, match_type = job["id"], job["job_uuid"], job["match_type"]

        heartbeat_stop = threading.Event()
        start_heartbeat(job_id, heartbeat_stop)
        try:
            _process_claimed_job(connection, cursor, job_id, match_type, job)
        finally:
            heartbeat_stop.set()

    except Exception as e:
        # Never leave a claimed job in `processing`: mark it failed.
        print(f"Error: {e}")
        if job_id is not None and connection is not None and cursor is not None:
            try:
                finish_job(connection, cursor, job_id, "failed", f"Unhandled worker error: {e}")
            except Exception as inner:
                print(f"Failed to mark job {job_id} failed: {inner}")
    finally:
        try:
            if cursor is not None:
                cursor.close()
            if connection is not None:
                connection.close()
        except Exception:
            pass


def _process_claimed_job(connection, cursor, job_id, match_type, job):
    """Work one already-claimed (`processing`) job."""
    search_params = json.loads(job["search_params"]) if isinstance(job["search_params"], str) else job["search_params"]
    person_id = search_params.get("person_id")

    # 1. Fetch the LinkedIn URL directly from the leads table using the slug
    cursor.execute("SELECT linkedin_url FROM leads WHERE linkedin_slug = %s", (person_id,))
    lead_row = cursor.fetchone()

    # 2. Extract the URL (The Gold Standard)
    linkedin_url = lead_row["linkedin_url"] if lead_row else None

    print(f"[{datetime.now()}] Processing {person_id} with URL: {linkedin_url}")

    if not linkedin_url:
        print(f"Skipping {person_id}: No LinkedIn URL found.")
        finish_job(connection, cursor, job_id, "failed", "No LinkedIn URL found for person")
        return

    # 3. The job is already claimed (`processing`) by claim_next_job.

    # 4. Call the provider (Prospeo is disabled; Anysite only).
    provider_error = None
    started = time.perf_counter()
    try:
        discovered_value = fetch_emails_from_anysite(linkedin_url)
    except ProviderError as e:
        discovered_value = None
        provider_error = str(e)
    latency_ms = int((time.perf_counter() - started) * 1000)

    outcome = "error" if provider_error else ("ok" if discovered_value else "empty")
    print(
        f"[{datetime.now()}] {WORKER_ID} job={job_id} provider=anysite "
        f"latency_ms={latency_ms} outcome={outcome}"
    )

    # 5. Inject Findings & 6. Finalize with correct status
    if provider_error:
        print(f"Provider failure for job {job_id}: {provider_error}")
        finish_job(connection, cursor, job_id, "failed", provider_error)
    elif discovered_value:
        column_name = "email" if match_type == "email" else "phone"
        db_value = json.dumps(discovered_value)
        cursor.execute(f"UPDATE people SET {column_name} = %s WHERE id = %s", (db_value, person_id))
        print(f"Success: Discovered {db_value}")
        finish_job(connection, cursor, job_id, "completed")
    else:
        print("Failed to find data. Status set to failed.")
        finish_job(connection, cursor, job_id, "failed", "No email found for person")


def main():
    print(f"[{datetime.now()}] {WORKER_ID} started (poll every {POLL_INTERVAL_SECONDS}s)")
    while True:
        try:
            process_pending_jobs()
        except Exception as e:
            print(f"[{datetime.now()}] {WORKER_ID} loop error: {e}")
        time.sleep(POLL_INTERVAL_SECONDS + random.uniform(0, POLL_INTERVAL_SECONDS * 0.25))


if __name__ == "__main__":
    main()
