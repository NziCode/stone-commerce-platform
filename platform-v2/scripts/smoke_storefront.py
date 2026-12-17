"""Exercise the real local Laravel API and production-mode storefront."""
from concurrent.futures import ThreadPoolExecutor
from contextlib import contextmanager, ExitStack
from pathlib import Path
import base64
import json
import os
import secrets
import subprocess
import sys
import tempfile
import time
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen

from playwright.sync_api import expect, sync_playwright

root = Path(__file__).resolve().parents[1]
php = os.environ.get("STONE_PHP", r"C:\xampp\php\php.exe")
node = os.environ.get("STONE_NODE", str(root / ".tools/node-v22.24.0-win-x64/node.exe"))
if not Path(node).is_file():
    node = os.environ.get("STONE_NODE", "node")
next_cli = str(root / "node_modules/next/dist/bin/next")
public = "http://127.0.0.1:3001"
api = "http://127.0.0.1:8000"

def get(url, headers=None, method="GET"):
    req = Request(url, headers=headers or {}, method=method)
    try:
        with urlopen(req, timeout=12) as res:
            return res.status, res.read(), res.headers
    except HTTPError as exc:
        return exc.code, exc.read(), exc.headers

@contextmanager
def process(args, env, log):
    with open(log, "wb") as stream:
        running = subprocess.Popen(args, cwd=root, env=env, stdout=stream, stderr=stream)
        try:
            yield running
        finally:
            if running.poll() is None:
                running.terminate()
            running.wait(timeout=15)

def await_up(url, running, log):
    for _ in range(60):
        if running.poll() is not None:
            break
        try:
            if get(url)[0] == 200:
                return
        except (OSError, URLError):
            pass
        time.sleep(.25)
    raise RuntimeError("Readiness failed: " + Path(log).read_text(errors="replace")[-2000:])

def browser_tests():
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.environ.get("STONE_CHROME", r"C:\Program Files\Google\Chrome\Application\chrome.exe"))
        raw = {}
        for locale, direction, sample in (("fa", "rtl", "بلوک نمونهٔ آفتاب"), ("en", "ltr", "Sample Sun Block")):
            for viewport in ({"width": 390, "height": 844}, {"width": 1280, "height": 900}):
                ctx = browser.new_context(viewport=viewport)
                page = ctx.new_page()
                page.goto(public + "/" + locale)
                expect(page.locator("html")).to_have_attribute("lang", locale)
                expect(page.locator("html")).to_have_attribute("dir", direction)
                expect(page.locator("link[rel=canonical]")).to_have_attribute("href", public + "/" + locale)
                expect(page.locator("link[hreflang=fa]")).to_have_attribute("href", public + "/fa")
                expect(page.locator("link[hreflang=en]")).to_have_attribute("href", public + "/en")
                expect(page.get_by_role("heading", name=sample)).to_be_visible()
                assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
                assert page.locator("script[type='application/ld+json']").count() == 1
                ctx.close()
        for locale in ("fa", "en"):
            observations = []
            for _ in range(10):
                floor = browser.new_context(viewport={"width": 390, "height": 844})
                ref = floor.new_page()
                ref.goto(public + "/floor.txt")
                base = ref.evaluate("performance.getEntriesByType('navigation')[0].responseStart")
                floor.close()
                with browser.new_context(viewport={"width": 390, "height": 844}) as ctx:
                    page = ctx.new_page()
                    page.add_init_script("""window.__lcp = 0;
                      new PerformanceObserver(list => { for (const e of list.getEntries()) window.__lcp = e.startTime; })
                        .observe({type:'largest-contentful-paint', buffered:true});""")
                    page.goto(public + "/" + locale)
                    page.wait_for_function("window.__lcp > 0", timeout=10000)
                    page.wait_for_timeout(250)
                    sample = page.evaluate("""() => ({
                      lcp: window.__lcp,
                      script_bytes: [...new Map(performance.getEntriesByType('resource')
                        .filter(e => e.initiatorType === 'script' || /[.]js(?:[?]|$)/.test(e.name))
                        .map(e => [e.name, e.encodedBodySize])).values()].reduce((a,b)=>a+b,0),
                      script_decoded_bytes: [...new Map(performance.getEntriesByType('resource')
                        .filter(e => e.initiatorType === 'script' || /[.]js(?:[?]|$)/.test(e.name))
                        .map(e => [e.name, e.decodedBodySize])).values()].reduce((a,b)=>a+b,0)
                    })""")
                    observations.append({**sample, "floor": base, "extra_lcp": sample["lcp"] - base})
            raw[locale] = observations
        browser.close()
        return raw

def run():
    with tempfile.TemporaryDirectory(prefix="stone-b02-") as directory, ExitStack() as stack:
        folder = Path(directory)
        database = folder / "test.sqlite"
        database.touch()
        token = secrets.token_urlsafe(36)
        env = dict(os.environ, APP_ENV="local", APP_DEBUG="false", DB_CONNECTION="sqlite",
                   DB_DATABASE=str(database), APP_KEY="base64:" + base64.b64encode(secrets.token_bytes(32)).decode(),
                   STOREFRONT_API_URL=api+"/api/v1", STOREFRONT_ORIGIN=public,
                   STOREFRONT_REVALIDATE_URL=public+"/api/revalidate", STOREFRONT_REVALIDATE_SECRET=token,
                   NEXT_TELEMETRY_DISABLED="1")
        for args in (["migrate", "--force"], ["db:seed", "--class=PublicHomeSeeder", "--force"]):
            subprocess.run([php, "artisan", *args], cwd=root, env=env, stdout=subprocess.DEVNULL, check=True)
        a = stack.enter_context(process([php, "-S", "127.0.0.1:8000", "-t", "public", "public/index.php"], env, folder/"api.log"))
        await_up(api + "/api/v1/home?locale=fa", a, folder/"api.log")
        w = stack.enter_context(process([node, next_cli, "start", "apps/storefront", "--hostname", "127.0.0.1", "--port", "3001"], env, folder/"web.log"))
        await_up(public + "/floor.txt", w, folder/"web.log")
        assert get(public + "/api/revalidate", method="POST")[0] == 401
        assert get(public + "/api/revalidate", headers={"Authorization": "Bearer wrong"}, method="POST")[0] == 401
        assert get(public + "/api/revalidate", headers={"Authorization": "Bearer " + token}, method="POST")[0] == 200
        assert get(public + "/fa")[0] == 200 and get(public + "/en")[0] == 200
        status, page, _ = get(public + "/en")
        assert status == 200 and b"Sample Sun Block" in page
        mutation = r"""require 'vendor/autoload.php'; $app=require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $row=Illuminate\Support\Facades\DB::table('public_home_pages')->where('locale','en')->value('content');
        $data=json_decode($row,true); $data['featured'][0]['name']='Updated synthetic block';
        $app->make(App\Modules\Storefront\Infrastructure\HomeProjection::class)->replace('en',$data);"""
        subprocess.run([php,"-r",mutation],cwd=root,env=env,check=True)
        for _ in range(12):
            if b"Updated synthetic block" in get(public + "/en")[1]:
                break
            time.sleep(.25)
        else:
            raise AssertionError("On-demand invalidation did not refresh the home HTML.")
        # Restore the original fake seed and clear the localized cache before rendering assertions.
        subprocess.run([php,"artisan","db:seed","--class=PublicHomeSeeder","--force"],cwd=root,env=env,stdout=subprocess.DEVNULL,check=True)
        for _ in range(12):
            if b"Sample Sun Block" in get(public + "/en")[1]:
                break
            time.sleep(.25)
        lcp = browser_tests()
        def measure(locale):
            command = [sys.executable, str(root/"scripts/measure_home.py"), public+"/"+locale, public+"/floor.txt",
                       "--pause","2","--vantage","local Windows loopback"]
            return json.loads(subprocess.check_output(command,text=True))
        # Keep timing runs sequential.
        result = {locale: measure(locale) for locale in ("fa","en")}
        output = root / ".tools/b02-local-measurements.json"
        output.parent.mkdir(exist_ok=True)
        output.write_text(json.dumps({"curl":result,"browser":lcp},indent=2),encoding="utf-8")
        for locale, runs in result.items():
            raw=lcp[locale]
            p75 = sorted(x["lcp"] for x in raw)[7]
            extra = sorted(x["extra_lcp"] for x in raw)[7]
            print(locale, "warm seconds", runs["warm"]["page"], "warm overhead", runs["warm"]["extra"],
                  "idle seconds", runs["after_idle"]["page"], "idle overhead", runs["after_idle"]["extra"],
                  "LCP p75 ms", p75, "LCP overhead p75 ms", extra, "JS bytes encoded/decoded",
                  raw[0]["script_bytes"],raw[0]["script_decoded_bytes"])
        print("4 rendering/viewport cases, 3 secret checks, and 1 live revalidation case passed.")

if __name__ == "__main__":
    run()
