"""Exercise the master and courier document workflows on disposable MariaDB and Chromium."""
import argparse
import io
import re
import time
from pathlib import Path
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright
from pypdf import PdfReader
from test_section_reports_windows import fixture, login


def check_print(page, title, reference):
    expect(page.get_by_role('heading', level=1)).to_have_text(title)
    button = page.get_by_role('button', name='Басып шығару / PDF')
    page.evaluate('window.print = () => { window.printRequested = true; }')
    button.click()
    assert page.evaluate('window.printRequested')
    page.emulate_media(media='print')
    expect(button).to_be_hidden()
    pdf = PdfReader(io.BytesIO(page.pdf(format='A4', print_background=True)))
    assert len(pdf.pages) == 1
    content = ''.join(pdf.pages[0].extract_text().split())
    for value in (title, reference):
        assert ''.join(value.split()) in content, (title, value)
    assert 'Басыпшығару/PDF' not in content
    page.emulate_media(media='screen')


def add_jobs(sql):
    sql("""INSERT INTO requests(id,client_id,master_id,device,problem,status,agreed_price) VALUES
        (1101,2103,2102,'QA-Courier-Notebook','Screen dim','Жаңа',0),
        (1102,2103,2102,'QA-Repaired-Notebook','Display replaced','Дайын',12500),
        (1103,2103,2104,'QA-Foreign-Device','Screen','Жаңа',0),
        (1104,2103,NULL,'QA-Unassigned-Device','Display','Жаңа',0);
        UPDATE requests SET accepted_at=NOW(),agreed_price=9500 WHERE id=1101;
        INSERT INTO repair_service_details(request_id,qr_token,booking_at,delivery_method,courier_status,
            courier_address,courier_phone,courier_note) VALUES
        (1101,REPEAT('a',64),CURRENT_DATE + INTERVAL 3 DAY + INTERVAL 10 HOUR,'courier','requested',
            'QA Pickup Street 42','+77000001234','QA entrance B');
        INSERT INTO repair_service_details(request_id,qr_token,received_at,warranty_until,warranty_part,warranty_terms)
            VALUES(1102,REPEAT('b',64),NOW(),CURRENT_DATE + INTERVAL 30 DAY,'Display','QA warranty');""")


def check_master(browser, host, password, sql):
    route = host + '/master_documents.php'
    with browser.new_context() as ctx:
        login(ctx, host, 'master', password)
        page = ctx.new_page()
        page.goto(host + '/master2.php')
        page.get_by_role('link', name='Құжаттар', exact=True).first.click()
        expect(page).to_have_url(route)
        expect(page.get_by_text('Сізге әзірге тапсырыс бекітілмеген.')).to_be_visible()
        add_jobs(sql)
        # An assigned pickup must remain accessible until the device reaches the service.
        with browser.new_context() as owner:
            login(owner, host, 'owner', password)
            orders = owner.new_page()
            orders.goto(host + '/admin2.php?page=orders')
            token = orders.locator('input[name=csrf_token]').first.input_value()
            blocked = owner.request.post(host + '/admin2.php?page=orders', form={
                'action':'status', 'id':'1101', 'status':'Дайын', 'csrf_token':token,
            })
            assert blocked.status == 409 and 'Құрылғы әлі сервиске қабылданбаған' in blocked.text()
            assert sql('SELECT status FROM requests WHERE id=1101') == 'Жаңа'
        page.reload()
        expect(page.get_by_role('heading', level=1)).to_have_text('Құжаттар')
        for foreign in ('QA-Foreign-Device', 'QA-Unassigned-Device'):
            assert foreign not in page.locator('main').inner_text()
        current = page.get_by_role('listitem').filter(has_text='QA-Courier-Notebook')
        assert current.get_by_role('link').all_text_contents() == ['Жұмыс парағы']
        ready = page.get_by_role('listitem').filter(has_text='QA-Repaired-Notebook')
        assert ready.get_by_role('link').all_text_contents() == [
            'Жұмыс парағы', 'Қабылдау актісі', 'Кепілдік талоны', 'Жөндеулі күйде алу актісі']
        for href in ready.get_by_role('link').evaluate_all('(links) => links.map(a => a.href)'):
            response = ctx.request.get(href)
            reference = '№ 1102' if urlsplit(href).path.endswith('/act2.php') else 'RP-1102'
            assert response.ok and reference in response.text(), (urlsplit(href).path, response.status)
        ready.get_by_role('link', name='Жұмыс парағы').click()
        expect(page.locator('.watermarked .paper-mark')).to_have_count(1)
        check_print(page, 'Жұмыс парағы', 'RP-1102')
        for number in (1103, 1104, 99999):
            response = ctx.request.get(route + '?id=' + str(number))
            assert response.status == 404 and 'no-store' in response.headers.get('cache-control', '')
    for account, status in [(None, 303), ('client', 403), ('owner', 403)]:
        with browser.new_context() as ctx:
            if account:
                login(ctx, host, account, password)
            for endpoint in (route, route + '?id=1102'):
                assert ctx.request.get(endpoint, max_redirects=0).status == status
    print('PASS master documents: empty and assigned-only list, all issued links, single-page Kazakh PDF and role boundaries', flush=True)


def check_courier(browser, host, password, sql):
    route = host + '/courier_track.php'
    with (browser.new_context() as owner, browser.new_context(viewport={'width': 390, 'height': 844}) as driver,
          browser.new_context() as outsider, browser.new_context() as expiring):
        login(owner, host, 'owner', password)
        staff = owner.new_page()
        staff_url = host + '/staff_service.php?view=courier&id=1101'
        staff.goto(staff_url)
        csrf = staff.locator('[name=csrf_token]').first.input_value()

        def staff_action(action, **values):
            response = owner.request.post(staff_url, form={'action': action, 'id': '1101', 'csrf_token': csrf, **values}, max_redirects=0)
            assert response.status == 303, (action, response.status)

        def fixture_invite():
            value = sql('SELECT invite_token FROM repair_courier_tracking WHERE request_id=1101')
            assert re.fullmatch('[a-f0-9]{64}', value)
            return value

        staff_action('courier', next='assigned')
        first_token = fixture_invite()
        link = driver.request.get(route + '?t=' + first_token, max_redirects=0)
        assert link.status == 303
        old_job = host + '/' + link.headers['location']
        assert re.fullmatch(r'j=[a-f0-9]{20}', urlsplit(old_job).query)
        staff_action('revoke_invite')
        assert driver.request.get(old_job).status == 410
        staff_action('invite')
        token = fixture_invite()
        assert token != first_token
        code = sql('SELECT pickup_code FROM repair_courier_tracking WHERE request_id=1101')
        assert re.fullmatch('[0-9]{6}', code)
        page = driver.new_page()
        page.goto(route)
        expect(page.get_by_role('heading', name='Курьер кабинеті')).to_be_visible()
        assert page.locator('main a[href*="?j="]').count() == 0
        assert outsider.request.post(route, form={'action': 'open', 'invite': token}).status == 403
        page.locator('[name=invite]').fill(route + '?t=' + token)
        page.get_by_role('button', name='Тапсырманы ашу').click()
        expect(page.get_by_role('heading', level=1)).to_have_text('Курьер тапсырмасы')
        job = page.url
        assert re.fullmatch(r'j=[a-f0-9]{20}', urlsplit(job).query)
        assert driver.request.get(job + '&doc=handoff').status == 409
        assert outsider.request.get(job + '&doc=route').status == 404
        # Admit a separate session with a short-lived grant to check receipt expiration without a 72-hour wait.
        sql('UPDATE repair_courier_tracking SET invite_until=NOW()+INTERVAL 5 SECOND WHERE request_id=1101')
        assert expiring.request.get(route + '?t=' + token, max_redirects=0).status == 303
        expiry_deadline = time.monotonic() + 5.1
        sql('UPDATE repair_courier_tracking SET invite_until=NOW()+INTERVAL 72 HOUR WHERE request_id=1101')
        page.goto(route)
        page.get_by_role('link').filter(has_text='QA-Courier-Notebook').click()
        page.get_by_role('link', name='Маршрут парағы').click()
        body = page.locator('main').inner_text()
        for value in ('QA Pickup Street 42', '+77000001234', 'QA entrance B'):
            assert value in body
        assert token not in body and code not in body
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
        check_print(page, 'Маршрут парағы', 'RP-1101')
        page.goto(job)
        page.locator('[name=code]').fill(code)
        page.locator('button[value=pickup]').click()
        expect(page.locator('button[value=deliver]')).to_be_visible()
        assert sql('SELECT courier_status FROM repair_service_details WHERE request_id=1101') == 'picked_up'
        page.get_by_role('link', name='Құрылғыны тапсыру актісі').click()
        expect(page.get_by_text('Курьер құрылғыны клиенттен қабылдады')).to_be_visible()
        assert page.get_by_text('Құрылғы сервис орталығына жеткізілді').count() == 0
        page.goto(job)
        page.locator('button[value=deliver]').click()
        expect(page.get_by_role('heading', name='Құрылғы сервиске жеткізілді')).to_be_visible()
        assert sql('SELECT courier_status FROM repair_service_details WHERE request_id=1101') == 'delivered'
        assert sql("SELECT GROUP_CONCAT(event_key ORDER BY id) FROM repair_courier_events WHERE request_id=1101 AND actor='courier'") == 'picked_up,delivered'
        assert driver.request.get(job + '&doc=route').status == 410
        assert outsider.request.get(job + '&doc=handoff').status == 404
        assert driver.request.get(old_job + '&doc=handoff').status in (404, 410)
        page.goto(route)
        expect(page.get_by_role('heading', name='Тапсыру актілері')).to_be_visible()
        assert page.locator('.job-list a').count() == 1
        assert 'QA-Courier-Notebook' not in page.locator('main').inner_text()
        page.locator('a[href*="doc=handoff"]').click()
        expect(page.get_by_text('Құрылғы сервис орталығына жеткізілді')).to_be_visible()
        for value in ('QA Pickup Street 42', '+77000001234', 'QA entrance B', token, code):
            assert value not in page.content()
        check_print(page, 'Құрылғыны тапсыру актісі', 'RP-1101')
        time.sleep(max(0, expiry_deadline - time.monotonic()))
        assert expiring.request.get(job + '&doc=handoff').status == 410
        assert 'RP-1101' not in expiring.request.get(route).text()
    print('PASS courier documents: mobile route PDF, invitation scoping, recorded pickup and delivery, private single-page receipt and closed route', flush=True)


def run(args):
    with fixture(args) as (host, password, hashed, approve, sql), sync_playwright() as pw:
        sql(f"""INSERT INTO users(id,full_name,email,phone,password,role) VALUES
            (2102,'QA Master','master@qa.invalid','','{hashed}','client'),
            (2103,'QA Client','client@qa.invalid','','{hashed}','client'),
            (2104,'QA Other','other@qa.invalid','','{hashed}','client')""")
        approve(2102, master=True)
        approve(2104, master=True)
        browser = pw.chromium.launch(executable_path=args.chrome)
        try:
            check_master(browser, host, password, sql)
            check_courier(browser, host, password, sql)
        finally:
            browser.close()


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--mysql-bin', type=Path, required=True)
    parser.add_argument('--php', type=Path, required=True)
    parser.add_argument('--chrome', default='C:/Program Files/Google/Chrome/Application/chrome.exe')
    run(parser.parse_args())
