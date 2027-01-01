"""Run against the built accounting export and a disposable loopback API."""
from contextlib import contextmanager
from functools import partial
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
import os
from pathlib import Path
import secrets
import subprocess
import tempfile
from threading import Thread
import time
from urllib.request import urlopen

from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get("STONE_PHP", r"C:\xampp\php\php.exe")
API_HOST = "http://localhost:8000"
WEB_HOST = "http://localhost:3000"
NEGATIVE_SCRIPT = """async () => {
    const result = await fetch('http://localhost:8000/api/v1/parties', {
        method: 'POST', credentials: 'include',
        headers: {'Content-Type': 'application/json', 'Accept':'application/json'},
        body: JSON.stringify({partyCode:'MISSING-XSRF',nameFa:'نمونه',roles:['customer']})
    });
    return result.status;
}"""


@contextmanager
def local_api(environment):
    options = dict(cwd=ROOT, env=environment, creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))
    subprocess.run([PHP, "artisan", "migrate", "--seed", "--force"], **options, check=True, stdout=subprocess.DEVNULL)
    process = subprocess.Popen(
        [PHP, "artisan", "serve", "--host=127.0.0.1", "--port=8000"],
        **options, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
    )
    try:
        for _ in range(50):
            if process.poll() is not None:
                raise RuntimeError("Unable to start disposable API.")
            try:
                with urlopen(API_HOST + "/up", timeout=1) as response:
                    if response.status == 200:
                        break
            except OSError:
                time.sleep(0.2)
        else:
            raise RuntimeError("Loopback API failed readiness.")
        yield
    finally:
        if os.name == "nt" and process.poll() is None:
            subprocess.run(["taskkill", "/PID", str(process.pid), "/T", "/F"], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        elif process.poll() is None:
            process.terminate()
        process.wait(timeout=10)


class StaticHandler(SimpleHTTPRequestHandler):
    def log_message(self, *_):
        pass


def check_fonts(page):
    page.evaluate("document.fonts.ready")
    wrong = page.locator("button,.btn,input,select,textarea,summary,dialog").evaluate_all(
        """nodes => nodes.filter(el => !getComputedStyle(el).fontFamily.startsWith('Vazirmatn'))
        .map(el => [el.tagName, el.className, getComputedStyle(el).fontFamily])"""
    )
    assert not wrong, wrong


def exercise(browser, passwords):
    for role, portal in (("admin", "admin"), ("accountant", "accountant"), ("viewer", "accountant")):
        context = browser.new_context()
        try:
            page = context.new_page()
            page.goto(WEB_HOST)
            check_fonts(page)
            page.get_by_label("نوع ورود").select_option(portal)
            page.get_by_label("ایمیل").fill(role + "@example.test")
            page.get_by_label("گذرواژه").fill(passwords[role])
            page.get_by_role("button", name="ورود", exact=True).click()
            expect(page.get_by_role("navigation", name="منوی حسابداری")).to_be_visible(timeout=12000)
            expect(page.locator("html")).to_have_attribute("dir", "rtl")
            if role == "viewer":
                expect(page.get_by_text("مشاهده‌گر", exact=True)).to_be_visible()
                expect(page.get_by_role("button", name="طرف‌حساب جدید")).to_have_count(0)
            else:
                page.get_by_role("link", name="طرف‌حساب‌ها", exact=True).click()
                expect(page.get_by_role("heading", name="طرف‌حساب‌ها")).to_be_visible()
            check_fonts(page)
            if role == "accountant":
                page.locator('a[href="#sales"]').click()
                page.locator("[data-new-document]").click()
                page.locator("[data-line]").first.wait_for()
                check_fonts(page)
                page.locator('a[href="#parties"]').click()
                page.locator("#parties").wait_for()
                assert page.evaluate(NEGATIVE_SCRIPT) == 419
                page.get_by_role("button", name="طرف‌حساب جدید").click()
                check_fonts(page)
                page.get_by_label("کد طرف‌حساب",exact=True).fill("B01-SMOKE")
                page.get_by_label("نام فارسی").fill("طرف آزمایشی")
                page.get_by_role("checkbox", name="مشتری").check()
                page.get_by_role("button", name="ذخیره").click()
                expect(page.get_by_text("طرف آزمایشی", exact=True)).to_be_visible()
                page.get_by_role("row").filter(has_text="طرف آزمایشی").locator("summary").click()
                page.get_by_role("button", name="ویرایش").click()
                page.get_by_label("نام فارسی").fill("طرف ویرایش‌شده")
                page.get_by_role("button", name="ذخیره").click()
                expect(page.get_by_text("طرف ویرایش‌شده", exact=True)).to_be_visible()
            with page.expect_response(API_HOST + "/api/v1/auth/logout", timeout=60000) as logout:
                page.get_by_role("button", name="خروج", exact=True).click()
            assert logout.value.ok
            expect(page.get_by_role("heading", name="ورود به حسابداری")).to_be_visible()
            page.reload()
            expect(page.get_by_role("heading", name="ورود به حسابداری")).to_be_visible()
        finally:
            context.close()
    print("3 browser role journeys passed; anonymous-after-logout, CSRF, create and edit verified.")


if __name__ == "__main__":
    with tempfile.TemporaryDirectory(prefix="stone-b01-test-") as directory:
        database = Path(directory) / "smoke.sqlite"
        database.touch()
        passwords = {role: secrets.token_urlsafe(24) for role in ("admin", "accountant", "viewer")}
        env = dict(os.environ, DB_CONNECTION="sqlite", DB_DATABASE=str(database), APP_ENV="local", APP_DEBUG="false")
        env.update({"DEMO_" + role.upper() + "_PASSWORD": value for role, value in passwords.items()})
        with ThreadingHTTPServer(("127.0.0.1", 3000), partial(StaticHandler, directory=ROOT / "apps/accounting/out")) as server:
            Thread(target=server.serve_forever, daemon=True).start()
            try:
                with local_api(env), sync_playwright() as playwright:
                    chrome = os.environ.get("STONE_CHROME", r"C:\Program Files\Google\Chrome\Application\chrome.exe")
                    browser = playwright.chromium.launch(executable_path=chrome)
                    exercise(browser, passwords)
                    browser.close()
            finally:
                server.shutdown()
