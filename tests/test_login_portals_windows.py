"""Browser and HTTP checks for the public login choices on a disposable MariaDB.

    python tests/test_login_portals_windows.py --mysql-bin C:/xampp/mysql/bin --php C:/xampp/php/php.exe
"""
import argparse
from pathlib import Path

from playwright.sync_api import expect, sync_playwright
from test_section_reports_windows import fixture


def run(args):
    with fixture(args) as (host, password, hashed, approve, sql), sync_playwright() as pw:
        sql("INSERT INTO users(id,full_name,email,phone,password,role) VALUES "
            f"(2102,'Master','master@qa.invalid','','{hashed}','client'),"
            f"(2103,'Client','client@qa.invalid','','{hashed}','client'),"
            f"(2104,'Legacy','legacy@qa.invalid','','{hashed}','user'),"
            f"(2105,'Unapproved','unapproved@qa.invalid','','{hashed}','master')")
        approve(2102, master=True)
        browser = pw.chromium.launch(executable_path=args.chrome)
        url = host + '/login2.php'
        try:
            for portal, label in [('client', 'Клиент'), ('master', 'Шебер')]:
                with browser.new_context(java_script_enabled=False) as ctx:
                    page = ctx.new_page()
                    page.goto(url)
                    nav = page.get_by_role('navigation', name='Кіру бөлімдері')
                    assert nav.get_by_role('link').all_text_contents() == ['Клиент', 'Шебер', 'Курьер']
                    assert nav.locator('[aria-current=page]').count() == 0
                    nav.get_by_role('link', name=label, exact=True).click()
                    expect(page).to_have_url(url + '?portal=' + portal)
                    expect(nav.get_by_role('link', name=label)).to_have_attribute('aria-current', 'page')
                    assert page.locator('a[href*="register.php"]').count() == (1 if portal == 'client' else 0)
                    page.locator('input[name=email]').fill(portal + '@qa.invalid')
                    page.locator('input[name=password]').fill(password)
                    page.locator('button[type=submit]').click()
                    expect(page).to_have_url(host + '/' + portal + '2.php')
            print('PASS client and approved master enter their own cabinets through both public links, without JavaScript')

            with browser.new_context(java_script_enabled=False) as ctx:
                page = ctx.new_page()
                page.goto(url)
                page.get_by_role('navigation', name='Кіру бөлімдері').get_by_role('link', name='Курьер').click()
                expect(page).to_have_url(host + '/courier_track.php')
                expect(page.get_by_role('heading', level=1)).to_have_text('Курьер кабинеті')
                expect(page.locator('form [name=invite]')).to_be_visible()
                assert page.locator('[name=password], [name=role], a[href*=register]').count() == 0
            print('PASS courier opens the invitation-based public cabinet without an account or JavaScript')

            for portal, account in [('client', 'master'), ('master', 'client'), ('master', 'unapproved'),
                                    ('client', 'owner'), ('master', 'owner')]:
                with browser.new_context() as ctx:
                    result = ctx.request.post(url + '?portal=' + portal, form={
                        'email': account + '@qa.invalid', 'password': password, 'role': 'admin'
                    }, max_redirects=0)
                    assert result.status == 200 and 'Электрондық пошта немесе құпиясөз қате.' in result.text()
                    assert ctx.request.get(host + '/admin2.php', max_redirects=0).status == 404
                    for cabinet in ('master2.php', 'client2.php'):
                        blocked = ctx.request.get(host + '/' + cabinet, max_redirects=0)
                        assert blocked.status == 303 and blocked.headers['location'] == 'login2.php'
            print('PASS mismatched roles, unapproved employee and owner on public portals receive no authenticated session')

            for suffix, account, home in [('', 'owner', 'admin'), ('', 'master', 'master'),
                                         ('', 'client', 'client'), ('?portal=client', 'legacy', 'client')]:
                with browser.new_context() as ctx:
                    res = ctx.request.post(url + suffix, form={
                        'email': account + '@qa.invalid', 'password': password
                    }, max_redirects=0)
                    assert res.status == 302 and res.headers['location'] == home + '2.php'
                    assert ctx.request.get(host + '/' + home + '2.php', max_redirects=0).status == 200
            with browser.new_context() as ctx:
                for suffix in ('?portal=admin', '?portal%5B%5D=master'):
                    assert ctx.request.get(url + suffix).status == 404
                page = ctx.new_page()
                page.goto(host + '/register.php')
                assert page.locator('[name=role], nav.auth-portals').count() == 0
                for requested in ('master', 'admin'):
                    email = f'public-{requested}@qa.invalid'
                    res = ctx.request.post(host + '/register.php', form={
                        'full_name': 'Public', 'email': email, 'phone': '', 'password': password, 'role': requested
                    })
                    assert res.ok and sql(f"SELECT role FROM users WHERE email='{email}'") == 'client'
            print('PASS default login compatibility, private owner access, legacy client row, unknown routes and client-only registration')
        finally:
            browser.close()


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--mysql-bin', type=Path, required=True)
    parser.add_argument('--php', type=Path, required=True)
    parser.add_argument('--chrome', default='C:/Program Files/Google/Chrome/Application/chrome.exe')
    run(parser.parse_args())
