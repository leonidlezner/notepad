"""Shared base for the Playwright UI tests.

UITestCase starts one `php -S` server (public/router.php) per test class, against the
MySQL test database, and one Playwright browser. Before each test it empties the
tables and creates the user alice (password "pw").
"""

import os
import signal
import socket
import subprocess
import sys
import tempfile
import time
import unittest
import urllib.error
import urllib.request

from playwright.sync_api import TimeoutError as PlaywrightTimeoutError
from playwright.sync_api import sync_playwright

import db

# Cmd on macOS, Ctrl elsewhere (Playwright has no portable 'ControlOrMeta' for keyboard.down).
MOD = 'Meta' if sys.platform == 'darwin' else 'Control'

TESTS_UI_DIR = os.path.dirname(os.path.abspath(__file__))
PROJECT_ROOT = os.path.dirname(TESTS_UI_DIR)
PUBLIC_DIR = os.path.join(PROJECT_ROOT, 'public')
ROUTER = os.path.join(PUBLIC_DIR, 'router.php')

_migrated = False


def php_bin():
    return os.environ.get('PHP_BIN', 'php')


def php_env():
    env = dict(os.environ)
    env['DB_NAME'] = db.db_config()['database']
    env['PHP_CLI_SERVER_WORKERS'] = '4'
    return env


def ensure_migrated():
    """Runs bin/migrate.php --test once per process so notebook_test has the schema."""
    global _migrated
    if _migrated:
        return
    result = subprocess.run(
        [php_bin(), os.path.join(PROJECT_ROOT, 'bin', 'migrate.php'), '--test'],
        cwd=PROJECT_ROOT,
        env=php_env(),
        capture_output=True,
        text=True,
        check=False,
    )
    if result.returncode != 0:
        raise RuntimeError(f'migrate.php --test failed:\n{result.stdout}{result.stderr}')
    _migrated = True


def free_port():
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as sock:
        sock.bind(('127.0.0.1', 0))
        return sock.getsockname()[1]


class PhpServer:
    """A `php -S` process serving public/ through router.php."""

    def __init__(self):
        self.port = free_port()
        self.url = f'http://127.0.0.1:{self.port}'
        self.process = None
        self.log_path = None

    def start(self, timeout=15):
        log_fd, self.log_path = tempfile.mkstemp(prefix='php-server-', suffix='.log')
        self.process = subprocess.Popen(
            [php_bin(), '-c', os.path.join(PROJECT_ROOT, 'php-dev.ini'), '-S', f'127.0.0.1:{self.port}', '-t', PUBLIC_DIR, ROUTER],
            cwd=PROJECT_ROOT,
            env=php_env(),
            stdout=log_fd,
            stderr=subprocess.STDOUT,
            start_new_session=True,  # own process group: php -S forks workers that must die too
        )
        os.close(log_fd)
        deadline = time.monotonic() + timeout
        while time.monotonic() < deadline:
            if self.process.poll() is not None:
                raise RuntimeError(f'php -S exited early:\n{self.log()}')
            try:
                with urllib.request.urlopen(self.url + '/accounts/login/', timeout=2):
                    return self
            except urllib.error.HTTPError:
                return self  # the server answers, even if with an error status
            except OSError:
                time.sleep(0.1)
        self.stop()
        raise RuntimeError(f'php -S did not answer within {timeout}s:\n{self.log()}')

    def log(self):
        try:
            with open(self.log_path, encoding='utf-8', errors='replace') as f:
                return f.read()
        except (OSError, TypeError):
            return ''

    def stop(self):
        if self.process is not None:
            self._signal_group(signal.SIGTERM)
            try:
                self.process.wait(timeout=5)
            except subprocess.TimeoutExpired:
                self._signal_group(signal.SIGKILL)
                self.process.wait()
        if self.log_path and os.path.exists(self.log_path):
            os.remove(self.log_path)
        self.process = None

    def _signal_group(self, sig):
        try:
            os.killpg(self.process.pid, sig)
        except ProcessLookupError:
            pass


class CspSafePage:
    """Wraps a Playwright Page so wait_for_function() works under the app's CSP.

    The app sends `script-src 'self'` (no 'unsafe-eval'). Playwright evaluates a *string*
    predicate of wait_for_function() with eval inside the page, which that CSP blocks.
    page.evaluate() runs through CDP and is not affected, so this polls it instead.
    Everything else is forwarded to the real page unchanged.
    """

    POLL_SECONDS = 0.05

    def __init__(self, page):
        self._page = page

    def __getattr__(self, name):
        return getattr(self._page, name)

    def wait_for_function(self, expression, arg=None, timeout=None, polling=None):
        timeout_ms = timeout or 5000
        deadline = time.monotonic() + timeout_ms / 1000
        while True:
            if arg is None:
                result = self._page.evaluate(expression)
            else:
                result = self._page.evaluate(expression, arg)
            if result:
                return result
            if time.monotonic() >= deadline:
                raise PlaywrightTimeoutError(
                    f'wait_for_function timed out after {timeout_ms} ms: {expression}'
                )
            time.sleep(self.POLL_SECONDS)


class UITestCase(unittest.TestCase):
    browser_name = 'chromium'

    @classmethod
    def setUpClass(cls):
        super().setUpClass()
        ensure_migrated()
        cls.server = PhpServer()
        cls.live_server_url = None
        try:
            cls.server.start()
            cls.live_server_url = cls.server.url
            cls.playwright = sync_playwright().start()
            cls.browser = getattr(cls.playwright, cls.browser_name).launch()
        except Exception:
            cls.server.stop()
            raise

    @classmethod
    def tearDownClass(cls):
        try:
            cls.browser.close()
            cls.playwright.stop()
        finally:
            cls.server.stop()
        super().tearDownClass()

    def setUp(self):
        db.truncate_all()
        self.user = db.User.objects.create_user('alice', password='pw')
        self.context = self.browser.new_context()
        self.raw_page = self.context.new_page()
        self.raw_page.set_default_timeout(10000)
        self.page = CspSafePage(self.raw_page)
        self.dialogs = []
        self.dialog_accept = True
        self.raw_page.on('dialog', self.on_dialog)

    def tearDown(self):
        self.context.close()

    def on_dialog(self, dialog):
        self.dialogs.append((dialog.type, dialog.message))
        if dialog.type == 'prompt':
            dialog.accept(self.prompt_answer)
        elif self.dialog_accept or dialog.type == 'beforeunload':
            dialog.accept()
        else:
            dialog.dismiss()

    prompt_answer = ''

    def login(self, username='alice', password='pw'):
        page = self.page
        page.goto(self.live_server_url + '/accounts/login/')
        page.fill('#id_username', username)
        page.fill('#id_password', password)
        page.click('button[type=submit]')

    def open_app(self):
        self.login()
        # #tree exists before the JS fetches the notes, so wait for the rendered tree:
        # either a row or the "No notes yet." hint.
        self.page.wait_for_selector('#tree .row, #tree .empty-tree')

    def row(self, text):
        return self.page.locator('#tree .row', has_text=text)

    def body_text(self):
        return self.page.evaluate(
            "[...document.querySelectorAll('#body .cm-line')].map(l => l.textContent).join('\\n')"
        )

    def status(self):
        return self.page.locator('#status').inner_text()

    def draft_keys(self):
        return self.page.evaluate(
            "Object.keys(localStorage).filter(k => k.startsWith('notebook:'))"
        )
