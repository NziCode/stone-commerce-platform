"""Run five rounds against the dedicated local MariaDB database named b06b_test."""
import argparse
import base64
import json
import os
from pathlib import Path
import subprocess
import tempfile
import time
import xml.etree.ElementTree as ET

parser = argparse.ArgumentParser()
parser.add_argument('--purchases-only', action='store_true')
parser.add_argument('--suite-only', action='store_true', help='Run the regular suite once on MariaDB')
parser.add_argument('--sales-only', action='store_true')
parser.add_argument('--expenses-only', action='store_true')
parser.add_argument('--waybills-only', action='store_true')
parser.add_argument('--stone-codes-only', action='store_true')
arguments = parser.parse_args()

ROOT = Path(__file__).resolve().parents[2]
PHP = os.environ.get("B06B_PHP", "php")
if (os.environ.get("DB_HOST"), os.environ.get("DB_DATABASE"), os.environ.get("DB_CONNECTION")) != ("127.0.0.1", "b06b_test", "mariadb") or os.environ.get("DB_URL"):
    raise SystemExit("Set DB_CONNECTION=mariadb, DB_HOST=127.0.0.1, DB_DATABASE=b06b_test and clear DB_URL.")
os.environ.update(APP_ENV="testing", APP_CONFIG_CACHE=str(ROOT/".tools/b06b-unused-config.php"),
                  DB_URL="", DB_SOCKET="", SESSION_DRIVER="array", CACHE_STORE="array")
os.environ["APP_KEY"] = "base64:" + base64.b64encode(os.urandom(32)).decode()

def php(*args, capture=False, timeout=600):
    result = subprocess.run([PHP, *args], cwd=ROOT, check=True, text=True, capture_output=capture, timeout=timeout)
    return result.stdout.strip() if capture else None

def require(condition, detail):
    if not condition:
        raise RuntimeError(detail)

def batch(commands):
    with tempfile.TemporaryDirectory(prefix="b06b-") as directory:
        path = Path(directory)
        workers = []
        try:
            for slot, (route, payload) in enumerate(commands):
                encoded = base64.b64encode(json.dumps(payload).encode()).decode()
                workers.append(subprocess.Popen(
                    [PHP, "tests/Concurrency/worker.php", directory, str(slot), route, encoded],
                    cwd=ROOT, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True))
            deadline = time.monotonic() + 60
            while len(list(path.glob("ready-*"))) != len(workers):
                if time.monotonic() > deadline or any(worker.poll() is not None for worker in workers):
                    raise RuntimeError("Workers failed to reach the barrier")
                time.sleep(.02)
            (path / "go").touch()
            results = []
            for worker in workers:
                out, err = worker.communicate(timeout=70)
                require(worker.returncode == 0, err)
                try:
                    results.append(json.loads(out))
                except ValueError as error:
                    raise RuntimeError(f"Worker output: {out!r}; stderr: {err!r}") from error
            return results
        finally:
            for worker in workers:
                if worker.poll() is None:
                    worker.kill()
                worker.communicate()

def line(account, currency, debit, credit):
    return dict(account_id=account, currency=currency, debit_minor=debit, credit_minor=credit)

date = "1405-01-02"
entry = dict(date=date, rates={"USD":"50", "EUR":"66.67"}, lines=[
    line(3,"USD",1,0), line(3,"USD",1,0), line(4,"USD",0,2),
    line(3,"EUR",3,0), line(4,"EUR",0,3), line(3,"IRR",5,0), line(4,"IRR",0,5),
])
received = dict(direction="received", party_id=1, cheque_number="4", bank_name="Fixture",
                issued_on=date, due_on="1405-02-01", date=date, currency_code="IRR",
                amount_minor=100, party_account_id=3, clearing_account_id=4,
                deposit_account_id=7)
issued = dict(direction="issued", party_id=1, cheque_number="4", bank_name="Fixture",
              issued_on=date, due_on="1405-02-01", date=date, currency_code="IRR",
              amount_minor=100, party_account_id=5, clearing_account_id=6, chequebook_id=1)
cases = {
 "journals": ([("journals",entry)] * 20, [201]*20),
 "bank": ([
     ("movements",dict(date=date,kind=kind,fund_id=1,amount_minor=amount,**target))
     for _ in range(4) for kind,amount,target in (
      ("receipt",20,{"offset_account_id":3}),("payment",5,{"offset_account_id":3}),("transfer",5,{"destination_id":2}))
   ], [201]*12),
 "cheque": (None, [200,409]),
 "deadlock": ([("deadlock",{})]*2,[200,200]),
 "close": ([("periods/1/close",{}),("journals",entry)],None),
 "rollback": ([("cheques",received)],[500]),
 "unique": ([("cheques",issued)]*2,[201,409]),
}

purchase = dict(supplier_id=1,date=date,currency_code="IRR",rial_rate="1",
    inventory_account_id=3,payable_account_id=5,freight_account_id=6,
    lines=[dict(name_fa="Fixture",stone_code=f"fixture-{index}",purchase_weight_kg="1000",
                price_per_ton_minor=50,freight_irr=2) for index in (1, 2)])
cases.update({"purchase-post":(None,[200,409]),"purchase-allocate":(None,[201,409])})
cases["stone-code-post"] = (None, [200,422])
sale = dict(buyer_id=1,date=date,currency_code="IRR",rial_rate="1",rate_type="fixed",
    receivable_account_id=3,revenue_account_id=8,cost_account_id=9,inventory_account_id=4,
    discount_minor=0,kind="invoice",lines=[dict(product_id=1,price_per_ton_minor=100,discount_minor=0)])
cases.update({"sale-post":([("sales-invoices",sale)]*2,[201,409]),
              "sale-allocate":(None,[201,409]),
              "sale-gateway":([("gateway-reference",{})]*2,[200,200]),
              "sale-number":(None,[201,201])})
cases["expense-settle"] = (None,[201,409])
cases.update({"waybill-post":(None,[200,201]),"waybill-settle":(None,[201,409])})
if arguments.waybills_only:
    cases = {key:value for key,value in cases.items() if key.startswith("waybill-")}
if arguments.expenses_only:
    cases = {"expense-settle": cases["expense-settle"]}
if arguments.sales_only:
    cases = {key: value for key, value in cases.items() if key.startswith("sale-")}
if arguments.purchases_only:
    cases = {key: value for key, value in cases.items() if key.startswith("purchase-")}
if arguments.stone_codes_only:
    cases = {"stone-code-post": cases["stone-code-post"]}

# Generate the same suite configuration with explicit target connection and absolute paths.
tree = ET.parse(ROOT/"phpunit.xml")
config = tree.getroot()
config.set("bootstrap",str(ROOT/"vendor/autoload.php"))
for item in config.iter("directory"):
    item.text = str(ROOT/item.text)
for env in config.findall("php/env"):
    if env.get("name") in {"DB_CONNECTION","DB_DATABASE"}:
        env.set("value",os.environ[env.get("name")])
if arguments.suite_only:
    cases = {}
else:
    php("artisan","migrate:fresh","--force")

for round_no in range(1,6):
    for case,(commands,expected) in cases.items():
        metadata = php("tests/Concurrency/state.php","seed",case,capture=True)
        if case == "journals":
            print(metadata,flush=True)
        if case == "cheque":
            registered=batch([("cheques",received)])[0]
            require(registered["status"]==201,registered)
            key=registered["body"]["id"]
            commands=[(f"cheques/{key}/transition",dict(status="collected",date=date,cash_account_id=1)),
                      (f"cheques/{key}/transition",dict(status="bounced",date=date))]
        if case.startswith("purchase-"):
            draft = batch([("purchase-invoices",purchase)])[0]
            require(draft["status"]==201,draft)
            url = f'purchase-invoices/{draft["body"]["id"]}'
            if case == "purchase-post":
                commands = [(url+"/post",{})]*2
            else:
                posted = batch([(url+"/post",{})])[0]
                require(posted["status"]==200, posted)
                paid = batch([("movements",dict(date=date,kind="payment",fund_id=1,
                    amount_minor=140,offset_account_id=5,party_id=1))])[0]
                require(paid["status"]==201, paid)
                commands = [(url+"/allocations",dict(kind="fund",source_id=paid["body"]["id"],amount_minor=70))]*2
        if case == "stone-code-post":
            drafts = batch([("purchase-invoices", {**purchase, "lines": [
                {**purchase["lines"][0], "stone_code": code},
            ]}) for code in ("  Block-۱۲٣  ", "BLOCK-١٢3")])
            require(all(row["status"] == 201 for row in drafts), drafts)
            commands = [(f'purchase-invoices/{row["body"]["id"]}/post', {}) for row in drafts]
        if case == "sale-allocate":
            posted = batch([("sales-invoices",sale)])[0]
            require(posted["status"]==201,posted)
            receipt = batch([("movements",dict(date=date,kind="receipt",fund_id=1,
                amount_minor=140,offset_account_id=3,party_id=1))])[0]
            require(receipt["status"]==201,receipt)
            commands = [(f'sales-invoices/{posted["body"]["id"]}/allocations',
                dict(kind="fund",source_id=receipt["body"]["id"],amount_minor=70))]*2
        if case == "sale-number":
            quotes = batch([("sales-invoices",{**sale,"kind":"proforma"})]*2)
            require(all(row["status"]==201 for row in quotes),quotes)
            second = {**sale,"lines":[{**sale["lines"][0],"product_id":2}]}
            commands = [("sales-invoices",sale),("sales-invoices",second)]
        if case == "expense-settle":
            expense=batch([("expenses",dict(date=date,category_id=1,expense_account_id=9,
                funding="payable",payable_account_id=5,party_id=1,description="Fixture",
                currency_code="IRR",amount_minor=100,rial_rate="1"))])[0]
            require(expense["status"]==201,expense)
            payment=batch([("movements",dict(date=date,kind="payment",fund_id=1,
                offset_account_id=5,party_id=1,amount_minor=140))])[0]
            require(payment["status"]==201,payment)
            commands=[(f'expenses/{expense["body"]["id"]}/settlements',
                dict(kind="fund",source_id=payment["body"]["id"],amount_minor=70))]*2
        if case.startswith("waybill-"):
            draft = batch([("purchase-invoices",{**purchase,"lines":[{**purchase["lines"][0],"freight_irr":100}]})])[0]
            require(draft["status"]==201,draft)
            draft_id = draft["body"]["id"]
            waybill = dict(number="B10-fixture",date=date,driver_id=1,payable_account_id=5,
                plate="fixture",origin="A",destination="B",advance_irr=0,
                lines=[dict(purchase_line_id=draft["body"]["lines"][0]["id"],weight_grams=1000000,freight_irr=100)])
            if case == "waybill-post":
                commands=[(f"purchase-invoices/{draft_id}/post",{}),("waybills",waybill)]
            else:
                registered=batch([("waybills",waybill)])[0]
                require(registered["status"]==201,registered)
                payment=batch([("movements",dict(date=date,kind="payment",fund_id=1,
                    offset_account_id=5,party_id=1,amount_minor=140))])[0]
                require(payment["status"]==201,payment)
                commands=[(f'waybills/{registered["body"]["id"]}/settlements',
                    dict(kind="fund",source_id=payment["body"]["id"],amount_irr=70))]*2
        results=batch(commands)
        if case == "sale-gateway":
            require(results[0]["body"] == results[1]["body"],results)
        statuses=[r["status"] for r in results]
        if expected is not None:
            require(sorted(statuses)==expected,(case,statuses,results))
        if case == "stone-code-post":
            rejected = next(result for result in results if result["status"] == 422)
            require(any(error["field"] == "lines.0.stone_code" and "قبلاً" in error["message"]
                        for error in rejected["body"]["errors"]), rejected)
        if case=="deadlock":
            require(sorted(r["attempts"] for r in results)==[1,2],results)
        if case=="close":
            require(statuses[0]==204 and statuses[1] in (201,409),results)
            rejected=batch([("journals",entry)])
            require(rejected[0]["status"]==409,rejected)
        php("tests/Concurrency/state.php","verify",case,str(int(201 in statuses)),capture=True)
        print(f"ROUND {round_no} {case} PASS {statuses}",flush=True)

with tempfile.TemporaryDirectory(prefix="b06b-config-") as tmp:
    config_path = Path(tmp) / "phpunit.xml"
    tree.write(config_path, encoding="utf-8", xml_declaration=True)
    for round_no in range(1, 2 if arguments.purchases_only or arguments.sales_only or arguments.expenses_only or arguments.waybills_only or arguments.stone_codes_only or arguments.suite_only else 6):
        print(f"ROUND {round_no} existing suite", flush=True)
        php("vendor/bin/pest", "--configuration", str(config_path), "--compact")
