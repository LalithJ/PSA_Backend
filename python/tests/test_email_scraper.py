"""Unit tests for python/email_scraper.py (no MySQL / no network).

Run from the repo root:  python -m unittest discover -s python/tests -v
"""

import importlib.util
import os
import re
import threading
import time
import unittest
from unittest import mock

import requests

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SCRIPT = os.path.join(ROOT, "email_scraper.py")


def load_module():
    spec = importlib.util.spec_from_file_location("email_scraper_under_test", SCRIPT)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


class FakeCursor:
    def __init__(self, db):
        self.db = db
        self.rowcount = 0
        self._rows = []

    def execute(self, sql, params=None):
        self.db.executed.append((sql, params))
        self._rows, self.rowcount = self.db.handle(sql, params)

    def fetchone(self):
        return self._rows[0] if self._rows else None

    def fetchall(self):
        return list(self._rows)

    def close(self):
        pass


class FakeDB:
    """Minimal in-memory stand-in for email_scraper_jobs / leads / people."""

    def __init__(self):
        self.lock = threading.Lock()
        self.executed = []
        self.jobs = {}
        self.leads = {}
        self.people = {}

    def add_job(self, job_id, match_type="email", person_id="p-1", status="pending"):
        self.jobs[job_id] = {
            "id": job_id,
            "job_uuid": f"uuid-{job_id}",
            "match_type": match_type,
            "search_params": '{"person_id": "%s"}' % person_id,
            "status": status,
            "progress": 0,
            "error_message": None,
            "started_at": None,
            "completed_at": None,
            "updated_at": None,
        }
        return self.jobs[job_id]

    def handle(self, sql, params):
        q = re.sub(r"\s+", " ", sql).strip().lower()
        with self.lock:
            if q.startswith("select * from email_scraper_jobs where status = 'pending'"):
                rows = [j for j in self.jobs.values() if j["status"] == "pending"]
                rows.sort(key=lambda j: j["id"])
                return rows[:1], 0

            if q.startswith("select id, job_uuid, match_type, search_params from email_scraper_jobs"):
                rows = [j for j in self.jobs.values() if j["status"] == "pending"]
                rows.sort(key=lambda j: j["id"])
                limit = int(params[0]) if params else 10
                return rows[:limit], 0

            if q.startswith("select linkedin_url from leads"):
                slug = params[0]
                url = self.leads.get(slug)
                return ([{"linkedin_url": url}] if url else []), 0

            if q.startswith("update email_scraper_jobs set status = 'processing'"):
                job_id = params[-1] if q.count("%s") == 1 else params[0]
                job = self.jobs.get(job_id)
                if not job:
                    return [], 0
                if "status = 'pending'" in q or "status = %s" in q:
                    if job["status"] != "pending":
                        return [], 0
                job["status"] = "processing"
                job["progress"] = 50
                if "started_at = now()" in q:
                    job["started_at"] = "NOW"
                if "updated_at = now()" in q:
                    job["updated_at"] = "NOW"
                return [], 1

            if q.startswith("update email_scraper_jobs set status = 'completed'"):
                job = self.jobs[params[0]]
                job["status"] = "completed"
                job["progress"] = 100
                if "completed_at = now()" in q:
                    job["completed_at"] = "NOW"
                if "error_message = null" in q:
                    job["error_message"] = None
                if "updated_at = now()" in q:
                    job["updated_at"] = "NOW"
                return [], 1

            if q.startswith("update email_scraper_jobs set status = 'failed'"):
                # params are either (error, id) or (id,)
                if len(params) == 2:
                    error, job_id = params
                else:
                    error, job_id = None, params[0]
                job = self.jobs[job_id]
                job["status"] = "failed"
                job["progress"] = 100
                if error is not None and "error_message = %s" in q:
                    job["error_message"] = error
                if "completed_at = now()" in q:
                    job["completed_at"] = "NOW"
                if "updated_at = now()" in q:
                    job["updated_at"] = "NOW"
                return [], 1

            if q.startswith("update email_scraper_jobs set updated_at = now()"):
                job_id = params[0]
                job = self.jobs.get(job_id)
                if job and job["status"] == "processing":
                    job["updated_at"] = "NOW"
                    return [], 1
                return [], 0

            if q.startswith("update people set"):
                col = "email" if "set email" in q else "phone"
                value, person_id = params
                self.people.setdefault(person_id, {})[col] = value
                return [], 1

        raise AssertionError(f"unexpected SQL: {sql}")

    def connection(self):
        db = self

        class FakeConnection:
            def cursor(self, dictionary=True):
                return FakeCursor(db)

            def commit(self):
                pass

            def close(self):
                pass

        return FakeConnection()


def provider_response(status_code=200, payload=None, text=""):
    response = mock.Mock()
    response.status_code = status_code
    response.text = text
    if payload is not None:
        response.json.return_value = payload
    return response


class EmailScraperTest(unittest.TestCase):
    def setUp(self):
        self.mod = load_module()
        self.db = FakeDB()

    def run_worker(self, db=None, post=None):
        db = db or self.db
        with mock.patch.object(self.mod, "get_db_connection", return_value=db.connection()), \
                mock.patch.object(self.mod.requests, "post", post or mock.Mock(side_effect=AssertionError("no provider call expected"))):
            self.mod.process_pending_jobs()

    # --- item j.1: timeout + error_message ---------------------------------

    def test_no_hardcoded_secrets(self):
        with open(SCRIPT, "r", encoding="utf-8") as fh:
            source = fh.read()
        self.assertNotRegex(source, r"pk_[A-Za-z0-9]")
        self.assertNotRegex(source, r"eyJ[A-Za-z0-9]")
        self.assertNotIn("Pr0x!m@Bet@", source)

    def test_provider_timeout_marks_job_failed_with_error_message(self):
        self.db.add_job(1)
        self.db.leads["p-1"] = "https://www.linkedin.com/in/someone"

        calls = []

        def post(*args, **kwargs):
            calls.append(kwargs)
            raise requests.Timeout("read timed out")

        self.run_worker(post=post)

        self.assertEqual(1, len(calls))
        self.assertEqual((10, 120), calls[0].get("timeout"))
        job = self.db.jobs[1]
        self.assertEqual("failed", job["status"])
        self.assertIn("timeout", job["error_message"])
        self.assertEqual(100, job["progress"])

    def test_provider_429_marks_job_failed_with_error_message(self):
        self.db.add_job(2)
        self.db.leads["p-1"] = "https://www.linkedin.com/in/someone"

        self.run_worker(post=lambda *a, **k: provider_response(429, text="slow down"))

        job = self.db.jobs[2]
        self.assertEqual("failed", job["status"])
        self.assertIn("429", job["error_message"])

    # --- item j.2: atomic claim --------------------------------------------

    def test_claim_is_atomic_only_one_worker_gets_the_job(self):
        self.db.add_job(1)
        conn_a, conn_b = self.db.connection(), self.db.connection()

        claimed_a = self.mod.claim_next_job(conn_a.cursor(), conn_a)
        claimed_b = self.mod.claim_next_job(conn_b.cursor(), conn_b)

        self.assertIsNotNone(claimed_a)
        self.assertEqual(1, claimed_a["id"])
        self.assertIsNone(claimed_b, 'second worker must not claim the same job')
        self.assertEqual('processing', self.db.jobs[1]['status'])
        self.assertEqual('NOW', self.db.jobs[1]['started_at'])

    def test_claim_skips_a_job_taken_by_another_worker(self):
        self.db.add_job(1)
        self.db.add_job(2)
        self.db.jobs[1]['status'] = 'processing'  # another worker already took it

        conn = self.db.connection()
        claimed = self.mod.claim_next_job(conn.cursor(), conn)

        self.assertEqual(2, claimed['id'])
        self.assertEqual('processing', self.db.jobs[1]['status'])
        self.assertIsNone(self.db.jobs[1]['started_at'], 'the other worker\'s job must not be re-claimed')

    def test_claim_returns_none_when_no_pending_jobs(self):
        conn = self.db.connection()
        self.assertIsNone(self.mod.claim_next_job(conn.cursor(), conn))

    # --- item j.3: completed_at / error_message on every exit path ---------

    def test_success_writes_completed_at(self):
        self.db.add_job(3)
        self.db.leads["p-1"] = "https://www.linkedin.com/in/someone"

        self.run_worker(post=lambda *a, **k: provider_response(200, payload=[{"email": "a@b.com"}]))

        job = self.db.jobs[3]
        self.assertEqual("completed", job["status"])
        self.assertEqual("NOW", job["completed_at"])
        self.assertIsNone(job["error_message"])
        self.assertEqual('["a@b.com"]', self.db.people["p-1"]["email"])

    def test_empty_provider_result_marks_failed_with_error_message_and_completed_at(self):
        self.db.add_job(4)
        self.db.leads["p-1"] = "https://www.linkedin.com/in/someone"

        self.run_worker(post=lambda *a, **k: provider_response(200, payload=[]))

        job = self.db.jobs[4]
        self.assertEqual("failed", job["status"])
        self.assertEqual("NOW", job["completed_at"])
        self.assertEqual("No email found for person", job["error_message"])

    def test_missing_lead_url_marks_failed_with_error_message_and_completed_at(self):
        self.db.add_job(5)

        self.run_worker()

        job = self.db.jobs[5]
        self.assertEqual("failed", job["status"])
        self.assertEqual("NOW", job["completed_at"])
        self.assertEqual("No LinkedIn URL found for person", job["error_message"])

    def test_unhandled_exception_marks_the_job_failed_not_processing(self):
        self.db.add_job(6)
        self.db.leads["p-1"] = "https://www.linkedin.com/in/someone"

        def boom(*a, **k):
            raise RuntimeError("unexpected provider crash")

        self.run_worker(post=boom)

        job = self.db.jobs[6]
        self.assertEqual("failed", job["status"])
        self.assertEqual("NOW", job["completed_at"])
        self.assertIn("unexpected provider crash", job["error_message"])

    def test_timeout_still_writes_completed_at(self):
        self.db.add_job(7)
        self.db.leads["p-1"] = "https://www.linkedin.com/in/someone"

        self.run_worker(post=mock.Mock(side_effect=requests.Timeout("slow")))

        self.assertEqual("NOW", self.db.jobs[7]["completed_at"])

    # --- item j.4: heartbeat -----------------------------------------------

    def test_heartbeat_touches_updated_at_while_the_provider_runs(self):
        self.db.add_job(8)
        self.db.leads["p-1"] = "https://www.linkedin.com/in/someone"

        def slow_post(*a, **k):
            time.sleep(0.3)
            return provider_response(200, payload=[{"email": "a@b.com"}])

        with mock.patch.object(self.mod, "HEARTBEAT_INTERVAL_SECONDS", 0.05):
            self.run_worker(post=slow_post)

        beats = [sql for sql, _ in self.db.executed if "set updated_at = now()" in sql.lower()]
        self.assertGreaterEqual(len(beats), 2, 'expected repeated heartbeats, got ' + str(len(beats)))
        self.assertEqual("completed", self.db.jobs[8]["status"])

    # --- item j.5: N workers -----------------------------------------------

    def test_n_workers_claim_distinct_jobs(self):
        for i in range(1, 4):
            self.db.add_job(i)

        claimed = []
        lock = threading.Lock()

        def worker():
            conn = self.db.connection()
            job = self.mod.claim_next_job(conn.cursor(), conn)
            with lock:
                claimed.append(job["id"] if job else None)

        threads = [threading.Thread(target=worker) for _ in range(5)]
        for t in threads:
            t.start()
        for t in threads:
            t.join()

        got = sorted(c for c in claimed if c is not None)
        self.assertEqual([1, 2, 3], got, 'each job must be claimed exactly once')
        self.assertEqual(2, claimed.count(None), 'the other workers find nothing to claim')
        for job in self.db.jobs.values():
            self.assertEqual('processing', job['status'])

    # --- item j.6: provider latency log ------------------------------------

    def test_latency_is_logged_per_job(self):
        import io
        from contextlib import redirect_stdout

        self.db.add_job(9)
        self.db.leads["p-1"] = "https://www.linkedin.com/in/someone"

        buffer = io.StringIO()
        with redirect_stdout(buffer):
            self.run_worker(post=lambda *a, **k: provider_response(200, payload=[{"email": "a@b.com"}]))

        output = buffer.getvalue()
        self.assertRegex(output, r"job=9 provider=anysite latency_ms=\d+ outcome=ok")

    # --- item l.4: 429 retry + per-worker concurrency cap ------------------

    def test_429_retries_with_exponential_backoff_then_succeeds(self):
        self.db.add_job(10)
        self.db.leads["p-1"] = "https://www.linkedin.com/in/someone"

        calls = {"n": 0}

        def post(*a, **k):
            calls["n"] += 1
            if calls["n"] < 3:
                return provider_response(429, text="slow down")
            return provider_response(200, payload=[{"email": "a@b.com"}])

        with mock.patch("time.sleep") as sleep:
            self.run_worker(post=post)

        self.assertEqual(3, calls["n"])
        self.assertEqual([2.0, 4.0], [c.args[0] for c in sleep.call_args_list])
        self.assertEqual("completed", self.db.jobs[10]["status"])

    def test_429_exhausts_the_bounded_attempts_and_fails_the_job(self):
        self.db.add_job(11)
        self.db.leads["p-1"] = "https://www.linkedin.com/in/someone"

        calls = {"n": 0}

        def post(*a, **k):
            calls["n"] += 1
            return provider_response(429, text="slow down")

        with mock.patch("time.sleep") as sleep:
            self.run_worker(post=post)

        self.assertEqual(4, calls["n"], 'PROVIDER_MAX_ATTEMPTS')
        self.assertEqual(3, sleep.call_count, 'no sleep after the last attempt')
        job = self.db.jobs[11]
        self.assertEqual("failed", job["status"])
        self.assertIn("429", job["error_message"])
        self.assertIn("after 4 attempts", job["error_message"])

    def test_retry_after_header_is_honoured_and_capped(self):
        resp = provider_response(429, text="slow down")
        resp.headers = {"Retry-After": "7"}
        with mock.patch.object(self.mod.requests, "post", return_value=resp), mock.patch("time.sleep") as sleep:
            with self.assertRaises(self.mod.ProviderError):
                self.mod.fetch_emails_from_anysite("u")
        self.assertEqual([7.0, 7.0, 8.0], [c.args[0] for c in sleep.call_args_list])

        resp2 = provider_response(429, text="slow down")
        resp2.headers = {"Retry-After": "9999"}
        with mock.patch.object(self.mod, "requests") as reqs, mock.patch("time.sleep") as sleep:
            reqs.post.return_value = resp2
            with self.assertRaises(self.mod.ProviderError):
                self.mod.fetch_emails_from_anysite("u")
        self.assertEqual([60.0, 60.0, 60.0], [c.args[0] for c in sleep.call_args_list])

    def test_provider_concurrency_is_capped_per_worker(self):
        self.mod._PROVIDER_SLOTS = threading.BoundedSemaphore(2)
        state = {"active": 0, "peak": 0}
        lock = threading.Lock()

        def post(*a, **k):
            with lock:
                state["active"] += 1
                state["peak"] = max(state["peak"], state["active"])
            time.sleep(0.05)
            with lock:
                state["active"] -= 1
            return provider_response(200, payload=[{"email": "a@b.com"}])

        with mock.patch.object(self.mod.requests, "post", side_effect=post):
            threads = [threading.Thread(target=self.mod.fetch_emails_from_anysite, args=("u",)) for _ in range(6)]
            for t in threads:
                t.start()
            for t in threads:
                t.join()

        self.assertLessEqual(state["peak"], 2, 'per-worker provider concurrency cap')
        self.assertGreaterEqual(state["peak"], 2, 'the test should actually overlap')


if __name__ == "__main__":
    unittest.main()
