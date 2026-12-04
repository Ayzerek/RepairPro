"""Run dashboard browser tests on Windows using an isolated MySQL/MariaDB instance.

Install Python Playwright, then supply local XAMPP and Chrome paths, for example:
python tests/test_dashboard_stats_windows.py --mysql-bin C:/xampp/mysql/bin --php C:/xampp/php/php.exe
"""
import argparse
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
import tempfile
import time

from playwright.sync_api import expect, sync_playwright


ROOT = Path(__file__).resolve().parents[1]
FLAGS = getattr(subprocess, "CREATE_NO_WINDOW", 0)


def unused_port():
    with socket.socket() as probe:
        probe.bind(("127.0.0.1", 0))
        return probe.getsockname()[1]


def wait_for_server(process, port):
    for _ in range(200):
        if process.poll() is not None:
            raise RuntimeError("Test server exited before it became ready.")
        try:
            with socket.create_connection(("127.0.0.1", port), timeout=0.1):
                return
        except OSError:
            time.sleep(0.1)
    raise RuntimeError("Test server did not become ready.")


def sign_in(context, host, email, password):
    response = context.request.post(host + "/login2.php", form={"email": email, "password": password}, max_redirects=0)
    assert response.status in (302, 303), response.status
    return response.headers["location"]


def check_owner_routes(host, password, sql, chrome):
    """Exercise the actual PHP login and private browser routes against the temporary database."""
    sql("""USE stats_test; INSERT INTO repair_service_details(request_id,qr_token,received_at)
        SELECT id,SHA2(CONCAT('stats-fixture-',id),256),CURRENT_TIMESTAMP FROM requests""")
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=str(chrome), headless=True)
        for account, role in [("one","client"), ("client","client"), ("master","master"), ("owner","admin")]:
            context = browser.new_context()
            sign_in(context, host, account + "@example.invalid", password)
            route = context.request.get(host + "/admin2.php?page=orders", max_redirects=0)
            assert route.status == (200 if role == "admin" else 404)
            assert "no-store" in route.headers["cache-control"]
            for view in ["schedule", "intake", "warranty"]:
                response = context.request.get(host + "/staff_service.php?view="+view, max_redirects=0)
                assert response.status == (403 if role == "client" else 200), (view, role, response.status)
                if role != "admin":
                    assert 'href="admin2.php' not in response.text()
            if role == "client":
                assert context.request.get(host + "/staff_service.php?tracking=1&id=101").status == 403
            if role != "admin":
                assert route.text() == 'Бет табылмады.'
                home = context.request.get(host + ("/master2.php" if role == "master" else "/client2.php"))
                assert 'href="admin2.php' not in home.text()
                assert context.request.post(host + "/admin2.php", form={"action":"status","id":101,"status":"Дайын"}).status == 404
            # 101 belongs to client 11 and master 12. 103 is assigned to another master.
            for doc in ["act2.php?type=agreement", "act2.php?type=payment", "act2.php?type=completion",
                        "service_document.php?type=intake"]:
                expected = 404 if account == "one" else 200
                first = context.request.get(host+"/"+doc+"&id=101", max_redirects=0)
                assert first.status == expected, (account, doc, first.status)
                if expected == 200:
                    assert 'class="paper-mark"' in first.text()
                    if doc == 'act2.php?type=payment':
                        assert 'ЖӨНДЕУ ҮШІН ТӨЛЕМ ШОТЫ' in first.text()
                        assert 'Төлем толығымен қабылданды' not in first.text()
                unrelated = context.request.get(host+"/"+doc+"&id=103", max_redirects=0)
                assert unrelated.status == (200 if role == "admin" else 404), (account, doc, unrelated.status)
                unassigned = context.request.get(host+"/"+doc+"&id=106", max_redirects=0)
                assert unassigned.status == (200 if role == 'admin' else 404), (account, doc, unassigned.status)
            if role == "admin":
                page = context.new_page()
                page.goto(host + "/admin2.php?page=orders")
                csrf = page.locator('[name=csrf_token]').first.input_value()
                form = {"action":"assign", "id":106, "csrf_token":csrf}
                rejected = context.request.post(host+"/admin2.php?page=orders", form={**form, "master_id":43})
                assert 'Мастер табылмады' in rejected.text()
                approved = context.request.post(host+"/admin2.php?page=orders", form={**form, "master_id":12})
                assert 'Мастер тағайындалды' in approved.text()
                page.get_by_role("link", name="Шығу").click()
                expect(page.get_by_role("heading", name="Жүйеге кіру")).to_be_visible()
                page.go_back()
                expect(page.locator("body")).to_have_text('Бет табылмады.')
                assert context.request.get(host + "/admin2.php", max_redirects=0).status == 404
            context.close()
        for email in ["other-admin@example.invalid", "other-master@example.invalid"]:
            blocked = browser.new_context()
            response = blocked.request.post(host+"/login2.php", form={"email":email,"password":password}, max_redirects=0)
            assert response.status == 200 and "қате" in response.text()
            assert blocked.request.get(host+"/admin2.php", max_redirects=0).status == 404
            blocked.close()
        revoked = browser.new_context()
        sign_in(revoked, host, "owner@example.invalid", password)
        sql("USE stats_test; DELETE FROM repair_staff_access WHERE user_id=41")
        assert revoked.request.get(host+"/admin2.php?page=reports", max_redirects=0).status == 404
        assert revoked.request.get(host+"/stats_data.php", max_redirects=0).status == 403
        assert revoked.request.get(host+"/staff_service.php?view=intake", max_redirects=0).status == 303
        sql(f"USE stats_test; INSERT INTO repair_staff_access(user_id,role,grant_key) VALUES(41,'admin','{secrets.token_hex(32)}')")
        assert revoked.request.get(host+"/admin2.php", max_redirects=0).status == 404
        browser.close()

def exercise(host, login_password, sql, chrome):
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=str(chrome), headless=True)
        for role, expected in {"client": 1, "master": 2, "admin": 3, "user": 2}.items():
            context = browser.new_context(viewport={"width": 1200, "height": 850}, reduced_motion="reduce")
            email = {"client":"client", "user":"other", "master":"master", "admin":"owner"}[role] + "@example.invalid"
            sign_in(context, host, email, login_password)
            api = host + "/stats_data.php"
            for days in (7, 30):
                # A caller cannot select another owner or elevate their role through the URL.
                response = context.request.get(api, params={"days": days, "client_id": 15, "role": "admin"})
                assert response.status == 200
                data = response.json()
                assert len(data["series"]) == data["days"] == days
                assert data["total"] == expected + int(days == 30 and role != "user")
                assert data["total"] == sum(data["series"].values()) == sum(data["states"].values())
                assert set(data) == {"days", "series", "total", "states", "updated_at"}
                assert "no-store" in response.headers["cache-control"]
            assert context.request.post(api).status == 405
            assert context.request.get(api, params={"days": 31}).status == 400
            if role == "user":
                context.close()
                continue

            page = context.new_page()
            page.clock.install()
            page.goto(host + "/" + {"master": "master2.php", "admin": "admin2.php", "client": "client2.php"}[role])
            stats = page.locator("[data-repair-stats]")
            expect(stats.locator("[data-total]")).to_have_text(str(expected))
            stats.get_by_role("button", name="30 күн").click()
            expect(stats.locator("[data-bars] button")).to_have_count(30)
            expect(stats.locator("[data-total]")).to_have_text(str(expected + 1))
            stats.locator("summary").click()
            expect(stats.locator("[data-table] tr")).to_have_count(30)
            stats.locator("summary").click()
            stats.locator("[data-bars] button").last.focus()
            page.keyboard.press("ArrowLeft")
            expect(stats.locator("[data-bars] button").nth(28)).to_be_focused()
            if role == "admin":
                expect(page.locator("[data-stats-admin-ring] .status-ring strong")).to_have_text(str(expected + 1))
            if role == "client":
                stats.get_by_role("button", name="7 күн").click()
                expect(stats.locator("[data-bars] button")).to_have_count(7)
                for total, mode in [(2, "manual"), (3, "timer"), (4, "focus")]:
                    sql("""USE stats_test; INSERT INTO requests(client_id,device,problem,status)
                        VALUES(11,'Test refresh','Fixture','Жаңа')""")
                    if mode == "manual":
                        stats.get_by_role("button", name="Статистиканы жаңарту").click()
                    elif mode == "timer":
                        page.clock.fast_forward(31000)
                    else:
                        page.evaluate("window.dispatchEvent(new Event('focus'))")
                    expect(stats.locator("[data-total]")).to_have_text(str(total))
                page.set_viewport_size({"width": 375, "height": 812})
                assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
                sql("USE stats_test; DELETE FROM requests WHERE device='Test refresh'")
            context.close()

        anonymous = browser.new_context()
        assert anonymous.request.get(host + "/stats_data.php").status == 401
        anonymous.close()
        context = browser.new_context()
        sign_in(context, host, "client@example.invalid", login_password)
        sql("USE stats_test; UPDATE requests SET created_at='2001-01-01' WHERE client_id=11")
        empty = context.request.get(host + "/stats_data.php").json()
        assert not empty["total"] and not any(empty["series"].values())
        sql("USE stats_test; UPDATE users SET role='master' WHERE id=11")
        assert context.request.get(host + "/stats_data.php").status == 403
        browser.close()


def run(args):
    mysql_bin, php = args.mysql_bin.resolve(), args.php.resolve()
    with tempfile.TemporaryDirectory(prefix="repairpro-stats-") as folder:
        temp = Path(folder)
        site, sessions, data = temp / "site", temp / "sessions", temp / "database"
        site.mkdir()
        sessions.mkdir()
        for name in ["admin2.php", "master2.php", "client2.php", "stats_data.php", "repair_service.php", "payment_service.php",
                     "courier_tracking.php", "courier_url.php", "auth.php", "auth_view.php", "login2.php", "logout2.php",
                     "staff_service.php", "client_service.php", "service_document.php", "act2.php", "register.php",
                     "inventory_service.php", "admin_report_data.php", "service_report_data.php", "admin_report.php"]:
            shutil.copy2(ROOT / name, site / name)
        for directory in ["desktop_assets", "staff_assets", "service_assets"]:
            shutil.copytree(ROOT/directory, site/directory)
        db_port = unused_port()
        password = secrets.token_hex(24)
        subprocess.run([mysql_bin / "mysql_install_db.exe", "--datadir=" + str(data),
                        "--password=" + password, "--port=" + str(db_port), "--silent"],
                       check=True, stdout=subprocess.DEVNULL, creationflags=FLAGS)
        database = subprocess.Popen([mysql_bin / "mysqld.exe", "--no-defaults", "--basedir=" + str(mysql_bin.parent),
                                     "--datadir=" + str(data), "--bind-address=127.0.0.1", "--port=" + str(db_port)],
                                    stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, creationflags=FLAGS)
        web = None
        try:
            wait_for_server(database, db_port)
            def sql(statement):
                subprocess.run([mysql_bin / "mysql.exe", "--no-defaults", "-uroot", "-h127.0.0.1",
                                "--port=" + str(db_port), "--protocol=tcp", "--default-character-set=utf8mb4"],
                               input=statement.encode(), env=dict(os.environ, MYSQL_PWD=password), check=True,
                               stdout=subprocess.DEVNULL, creationflags=FLAGS)
            sql("CREATE DATABASE stats_test CHARACTER SET utf8mb4; USE stats_test;\n"
                + (ROOT / "database.sql").read_text(encoding="utf-8") + "\n"
                + "\n".join(path.read_text(encoding="utf-8") for path in sorted((ROOT/"migrations").glob("*.sql"))))
            sql("""USE stats_test; SET time_zone='+05:00';
                INSERT INTO users(id,full_name,email,phone,password,role) VALUES
                (11,'Fixture A','client@example.invalid','1','unused','client'),
                (12,'Fixture B','master@example.invalid','2','unused','master'),
                (15,'Fixture C','other@example.invalid','3','unused','user'),
                (1,'Fixture ID one','one@example.invalid','4','unused','client'),
                (41,'Fixture owner','owner@example.invalid','5','unused','admin'),
                (42,'Unapproved','other-admin@example.invalid','6','unused','admin'),
                (43,'Unapproved employee','other-master@example.invalid','7','unused','master');
                INSERT INTO requests(id,client_id,master_id,device,problem,status,created_at) VALUES
                (101,11,12,'A','Fixture','Жаңа',CURRENT_DATE),
                (102,11,12,'B','Fixture','Дайын',CURRENT_DATE - INTERVAL 20 DAY),
                (103,15,99,'C','Fixture','Жөнделуде',CURRENT_DATE - INTERVAL 1 DAY),
                (104,15,12,'D','Fixture','Жаңа',CURRENT_DATE - INTERVAL 2 DAY),
                (105,15,12,'E','Fixture','Жаңа',CURRENT_DATE - INTERVAL 30 DAY),
                (106,15,NULL,'F','Fixture','Дайын','2001-01-01')""")
            dsn = f"mysql:host=127.0.0.1;port={db_port};dbname=stats_test;charset=utf8mb4"
            (site / "db2.php").write_text(
                f"<?php $pdo=new PDO({json.dumps(dsn)},'root',{json.dumps(password)},"
                "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);",
                encoding="utf-8")
            login_password = secrets.token_urlsafe(24)
            hashed = subprocess.run([php,"-n","-r","echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);"],
                                    input=login_password.encode(), stdout=subprocess.PIPE, check=True, creationflags=FLAGS).stdout.decode()
            sql(f"USE stats_test; UPDATE users SET password='{hashed}'; INSERT INTO repair_staff_access(user_id,role,grant_key) VALUES "
                f"(12,'master','{secrets.token_hex(32)}'),(41,'admin','{secrets.token_hex(32)}')")
            http_port = unused_port()
            web = subprocess.Popen([php, "-n", "-d", "extension_dir=" + str(php.parent / "ext"), "-d",
                                    "extension=pdo_mysql", "-d", "session.save_path=" + str(sessions), "-S",
                                    f"127.0.0.1:{http_port}", "-t", site], stdout=subprocess.DEVNULL,
                                   stderr=subprocess.DEVNULL, creationflags=FLAGS)
            wait_for_server(web, http_port)
            host = f"http://127.0.0.1:{http_port}"
            check_owner_routes(host, login_password, sql, args.chrome)
            exercise(host, login_password, sql, args.chrome)
        finally:
            if web:
                web.terminate()
                web.wait(15)
            database.terminate()
            database.wait(15)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--mysql-bin", type=Path, required=True)
    parser.add_argument("--php", type=Path, required=True)
    parser.add_argument("--chrome", type=Path, default=Path("C:/Program Files/Google/Chrome/Application/chrome.exe"))
    run(parser.parse_args())
    print("Dashboard statistics checks passed.")
