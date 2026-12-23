"""Real-MySQL multi-worker smoke test (item l.2).

10 pending jobs, 3 real worker processes, a fake provider that sleeps 200 ms.
Asserts every job is processed exactly once (one provider call per job).

Requires a local MySQL and is opt-in:

    PSB_TEST_MYSQL=1 python -m unittest python.tests.test_multiworker_mysql -v

Connection is configured with DB_HOST / DB_PORT / DB_USER / DB_PASSWORD /
DB_NAME (defaults: 127.0.0.1:3306 root / "" / people_search_gui_worker_test).
The database is created and dropped by the test.
"""

import json
import os
import subprocess
import sys
import tempfile
import time
import unittest

import mysql.connector

HERE = os.path.dirname(os.path.abspath(__file__))
CHILD = os.path.join(HERE, "worker_child.py")

DB = {
    "host": os.environ.get("DB_HOST", "127.0.0.1"),
    "port": int(os.environ.get("DB_PORT", "3306")),
    "user": os.environ.get("DB_USER", "root"),
    "password": os.environ.get("DB_PASSWORD", ""),
    "database": os.environ.get("DB_NAME", "people_search_gui_worker_test"),
}


def connect(with_db=True):
    cfg = dict(DB)
    if not with_db:
        cfg.pop("database")
    return mysql.connector.connect(**cfg)


@unittest.skipUnless(os.environ.get("PSB_TEST_MYSQL") == "1", "set PSB_TEST_MYSQL=1 to run")
class MultiWorkerMySQLTest(unittest.TestCase):
    def setUp(self):
        admin = connect(with_db=False)
        cur = admin.cursor()
        cur.execute("DROP DATABASE IF EXISTS `%s`" % DB["database"])
        cur.execute("CREATE DATABASE `%s`" % DB["database"])
        admin.commit()
        cur.close()
        admin.close()

        self.db = connect()
        cur = self.db.cursor()
        cur.execute("""
            CREATE TABLE email_scraper_jobs (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                job_uuid CHAR(36) NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                status VARCHAR(255) NOT NULL DEFAULT 'pending',
                progress INT NOT NULL DEFAULT 0,
                error_message TEXT NULL,
                search_params JSON NULL,
                search_type VARCHAR(255) NOT NULL DEFAULT 'contact_enrichment',
                match_type VARCHAR(255) NOT NULL,
                started_at TIMESTAMP NULL,
                completed_at TIMESTAMP NULL,
                created_at TIMESTAMP NULL,
                updated_at TIMESTAMP NULL
            )
        """)
        cur.execute("CREATE TABLE leads (id INT AUTO_INCREMENT PRIMARY KEY, linkedin_slug VARCHAR(255), linkedin_url VARCHAR(500))")
        cur.execute("CREATE TABLE people (id VARCHAR(36) PRIMARY KEY, email TEXT NULL, phone VARCHAR(100) NULL)")

        for i in range(1, 11):
            person_id = "person-%02d" % i
            cur.execute("INSERT INTO people (id, email, phone) VALUES (%s, NULL, NULL)", (person_id,))
            cur.execute("INSERT INTO leads (linkedin_slug, linkedin_url) VALUES (%s, %s)",
                        (person_id, "https://www.linkedin.com/in/person-%02d" % i))
            cur.execute(
                "INSERT INTO email_scraper_jobs (job_uuid, user_id, status, progress, search_params, match_type) "
                "VALUES (%s, 1, 'pending', 0, %s, 'email')",
                ("uuid-%02d" % i, json.dumps({"person_id": person_id})),
            )
        self.db.commit()
        cur.close()

    def tearDown(self):
        self.db.close()
        admin = connect(with_db=False)
        cur = admin.cursor()
        cur.execute("DROP DATABASE IF EXISTS `%s`" % DB["database"])
        admin.commit()
        cur.close()
        admin.close()

    def test_three_workers_process_ten_jobs_exactly_once(self):
        log_path = os.path.join(tempfile.gettempdir(), "psb_worker_calls_%d.log" % os.getpid())
        if os.path.exists(log_path):
            os.remove(log_path)

        env = dict(os.environ)
        env.update({
            "DB_HOST": DB["host"],
            "DB_PORT": str(DB["port"]),
            "DB_USER": DB["user"],
            "DB_PASSWORD": DB["password"],
            "DB_NAME": DB["database"],
        })

        procs = [
            subprocess.Popen([sys.executable, CHILD, "w%d" % n, "0.2", log_path], env=env,
                             stdout=subprocess.PIPE, stderr=subprocess.PIPE)
            for n in range(1, 4)
        ]
        for proc in procs:
            out, err = proc.communicate(timeout=60)
            self.assertEqual(0, proc.returncode, "worker failed: %s %s" % (out[-500:], err[-500:]))

        cur = self.db.cursor(dictionary=True)
        cur.execute("SELECT id, status, error_message, completed_at FROM email_scraper_jobs ORDER BY id")
        jobs = cur.fetchall()
        cur.execute("SELECT id, email FROM people ORDER BY id")
        people = cur.fetchall()
        cur.close()

        self.assertEqual(10, len(jobs))
        for job in jobs:
            self.assertEqual("completed", job["status"], "job %s: %s" % (job["id"], job["error_message"]))
            self.assertIsNotNone(job["completed_at"])

        for person in people:
            self.assertEqual('["fake@example.com"]', person["email"], "person %s" % person["id"])

        with open(log_path, "r", encoding="utf-8") as fh:
            calls = [json.loads(line) for line in fh if line.strip()]
        urls = [c["url"] for c in calls]
        self.assertEqual(10, len(calls), "provider calls: %s" % calls)
        self.assertEqual(10, len(set(urls)), "a job was processed more than once: %s" % urls)
        self.assertEqual(sorted("https://www.linkedin.com/in/person-%02d" % i for i in range(1, 11)), sorted(urls))

        workers = sorted({c["worker"] for c in calls})
        self.assertGreaterEqual(len(workers), 2, "expected work to be spread across workers, got %s" % workers)
        os.remove(log_path)


if __name__ == "__main__":
    unittest.main()
