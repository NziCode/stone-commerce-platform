import functools
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
import sys
from pathlib import Path
import threading
from playwright.sync_api import sync_playwright, expect
work=Path(sys.argv[1])
php_release=next((work/"web/b04b-releases").glob("b04c-000003-*"))
next_release=Path(sys.argv[2])
for port, directory in ((8951,php_release),(8952,next_release)):
    class Handler(SimpleHTTPRequestHandler):
        def log_message(self,*args): pass
    server=ThreadingHTTPServer(("127.0.0.1",port),functools.partial(Handler,directory=directory))
    threading.Thread(target=server.serve_forever,daemon=True).start()
def projection(page):
    return page.evaluate("""() => ({
      title:document.title, lang:document.documentElement.lang, dir:document.documentElement.dir,
      main:document.querySelector('main').innerText,
      links:[...document.querySelectorAll('main a')].map(a=>[a.getAttribute('href'),a.textContent]),
      metadata:[...document.querySelectorAll('head link[rel=canonical],head link[rel=alternate],head meta[name=description],head meta[property^="og:"]')].map(a=>a.outerHTML),
      json:JSON.parse(document.querySelector('script[type="application/ld+json"]').textContent)
    })""")
with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path=r"C:\Program Files\Google\Chrome\Application\chrome.exe")
    for lang in ('fa','en'):
        patched=browser.new_page()
        reference=browser.new_page()
        patched.goto(f"http://127.0.0.1:8951/{lang}/")
        patched.evaluate("window.b04c = 123")
        for path in ('stones/','stones/sample/'):
            patched.locator(f'nav a[href="/{lang}/{path}"]').click()
            expect(patched.locator('main')).to_contain_text('B04C-000003')
            assert patched.evaluate("window.b04c") == 123
            reference.goto(f"http://127.0.0.1:8952/{lang}/{path}")
            a,b=projection(patched),projection(reference)
            assert a==b, (lang,path,{k:(a[k],b[k]) for k in a if a[k]!=b[k]})
        print(lang,"PASS list/product DOM, metadata, canonical, hreflang, JSON-LD and no document reload")
