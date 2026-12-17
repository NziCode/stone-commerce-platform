import functools
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
import os
from pathlib import Path
import sys
import threading
from playwright.sync_api import sync_playwright, expect

release = Path(sys.argv[1]).resolve()
description = 'متن ساختگی «سنگ» <script> & "quotes" 🇮🇷 — English ' + 'word' * 70

class Handler(SimpleHTTPRequestHandler):
    def log_message(self, *_):
        pass

server = ThreadingHTTPServer(("127.0.0.1", 8955), functools.partial(Handler, directory=release))
threading.Thread(target=server.serve_forever, daemon=True).start()
try:
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.environ.get(
            "STONE_CHROME", r"C:\Program Files\Google\Chrome\Application\chrome.exe"))
        for locale in ("fa", "en"):
            page = browser.new_page()
            page.goto(f"http://127.0.0.1:8955/{locale}/")
            page.evaluate("window.b04d = 1")
            page.locator(f'nav a[href="/{locale}/stones/p-0001/"]').click()
            expect(page.locator("[data-description]")).to_have_text(description)
            assert page.evaluate("window.b04d") == 1
            assert page.locator("[data-description] script").count() == 0
            meta = page.locator('meta[name="description"]').get_attribute("content")
            assert meta == description[:155]
            structured = page.locator('script[type="application/ld+json"]').text_content()
            assert "</script>" not in structured and "<script>" not in structured
            assert page.evaluate("""() => JSON.parse(document.querySelector(
              'script[type="application/ld+json"]').textContent).description""") == description
            direct = browser.new_page()
            direct.goto(page.url)
            assert direct.locator("[data-description]").text_content() == page.locator("[data-description]").text_content()
            assert direct.title() == page.title()
            assert direct.locator('link[rel="canonical"]').get_attribute("href") == page.locator('link[rel="canonical"]').get_attribute("href")
            print(locale, "PASS escaping, JSON-LD, 155-code-point meta, direct and client navigation", flush=True)
finally:
    server.shutdown()
    server.server_close()
