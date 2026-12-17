"""Real local HTTP regression: callback during a pending start; no SDK/model calls."""
from concurrent.futures import ThreadPoolExecutor
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import shutil
import json
import os
from pathlib import Path
import signal
import socket
import subprocess
import tempfile
import threading
import time
import unittest
from urllib.error import URLError
from urllib.request import urlopen


def free_port():
    with socket.socket() as listener:
        listener.bind(("127.0.0.1", 0))
        return listener.getsockname()[1]


class CallbackTests(unittest.TestCase):
    def run_callback(self, workers):
        php_port = free_port()
        agent_port = free_port()

        class Agent(BaseHTTPRequestHandler):
            def do_GET(self):
                try:
                    with urlopen("http://127.0.0.1:%d/policy" % php_port, timeout=0.5) as reply:
                        permitted = reply.status == 200
                except (URLError, TimeoutError, socket.timeout):
                    permitted = False
                body = json.dumps({"policy_available": permitted}).encode()
                self.send_response(200)
                self.end_headers()
                self.wfile.write(body)

            def log_message(self, *_):
                pass

        agent = ThreadingHTTPServer(("127.0.0.1", agent_port), Agent)
        thread = threading.Thread(target=agent.serve_forever, daemon=True)
        thread.start()
        with tempfile.TemporaryDirectory(prefix="orbit-callback-fixture-") as directory:
            router = Path(directory) / "router.php"
            router.write_text('''<?php
header('Content-Type: application/json');
if ($_SERVER['REQUEST_URI'] !== '/start') { echo '{"ok":true}'; return; }
$options = stream_context_create(['http'=>['timeout'=>2]]);
echo file_get_contents('http://127.0.0.1:AGENT_PORT/callback', false, $options);
'''.replace("AGENT_PORT", str(agent_port)))
            env = dict(os.environ, PHP_CLI_SERVER_WORKERS=str(workers))
            php = subprocess.Popen([shutil.which("php") or "php", "-S", "127.0.0.1:%d" % php_port, str(router)], env=env,
                                   stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
            try:
                for attempt in range(100):
                    try:
                        with urlopen("http://127.0.0.1:%d/policy" % php_port, timeout=0.1):
                            break
                    except URLError:
                        time.sleep(0.02)
                def start(_):
                    with urlopen("http://127.0.0.1:%d/start" % php_port, timeout=5) as reply:
                        return json.load(reply)["policy_available"]
                with ThreadPoolExecutor(max_workers=4) as executor:
                    answers = list(executor.map(start, range(4 if workers > 1 else 1)))
                return answers
            finally:
                os.killpg(php.pid, signal.SIGTERM)
                php.wait(timeout=5)
                agent.shutdown()
                agent.server_close()

    def test_single_worker_reproduces_the_refused_policy_callback(self):
        self.assertEqual(self.run_callback(1), [False])

    def test_startup_capacity_allows_four_concurrent_starts_and_policy_callbacks(self):
        profile = (Path(__file__).resolve().parent.parent / "Procfile.subscription").read_text().splitlines()[0]
        self.assertIn("PHP_CLI_SERVER_WORKERS=8", profile)
        self.assertIn("--no-reload", profile)
        self.assertEqual(self.run_callback(8), [True] * 4)


if __name__ == "__main__":
    unittest.main()
