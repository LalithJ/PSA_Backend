"""One real worker process for the multi-worker smoke test.

Imports the real worker module, swaps the paid provider for a sleeping fake
that appends one line per provider call to a log file, then drains the queue.
It talks to the same MySQL database as the parent test.

Usage: python worker_child.py <worker_id> <sleep_seconds> <call_log_path> [heartbeat_seconds]
"""

import json
import os
import sys
import time

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.dirname(HERE))

import email_scraper  # noqa: E402


def main():
    worker_id = sys.argv[1]
    delay = float(sys.argv[2])
    log_path = sys.argv[3]
    heartbeat = float(sys.argv[4]) if len(sys.argv) > 4 else 0.2

    def fake_provider(linkedin_url):
        time.sleep(delay)
        with open(log_path, "a", encoding="utf-8") as fh:
            fh.write(json.dumps({"worker": worker_id, "url": linkedin_url}) + "\n")
        return ["fake@example.com"]

    email_scraper.WORKER_ID = worker_id
    email_scraper.fetch_emails_from_anysite = fake_provider
    email_scraper.HEARTBEAT_INTERVAL_SECONDS = heartbeat

    deadline = time.time() + 30
    while time.time() < deadline:
        email_scraper.process_pending_jobs()
        connection = email_scraper.get_db_connection()
        try:
            cursor = connection.cursor()
            cursor.execute("SELECT COUNT(*) FROM email_scraper_jobs WHERE status = 'pending'")
            pending = cursor.fetchone()[0]
            cursor.close()
        finally:
            connection.close()
        if pending == 0:
            break
        time.sleep(0.05)


if __name__ == "__main__":
    main()
