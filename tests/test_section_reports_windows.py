"""Run owner reports and stock management against a disposable local MariaDB and headless Chromium.

Requires Playwright and pypdf. On a Windows XAMPP installation:
python tests/test_section_reports_windows.py --mysql-bin C:/xampp/mysql/bin --php C:/xampp/php/php.exe
"""
import argparse
import contextlib
from decimal import Decimal
import io
import json
import os
import re
import secrets
import shutil
import subprocess
import tempfile
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright
from pypdf import PdfReader

from test_dashboard_stats_windows import FLAGS, ROOT, unused_port, wait_for_server


SECTIONS = ('dashboard', 'orders', 'clients', 'masters', 'inventory', 'purchase', 'finance', 'stages',
            'notifications', 'logs', 'schedule', 'courier', 'intake', 'warranty', 'service_orders')
REPORT = '/admin_report.php?section='


@contextlib.contextmanager
def fixture(args):
    mysql, php = args.mysql_bin.resolve(), args.php.resolve()
    db_port = unused_port()
    db_password, password = secrets.token_hex(24), secrets.token_hex(16)
    with tempfile.TemporaryDirectory(prefix='repairpro-owner-reports-') as folder:
        temp = Path(folder)
        site, sessions = temp / 'site', temp / 'sessions'
        site.mkdir()
        sessions.mkdir()
        # Each fixture includes the application implementation but uses its own PDO configuration.
        for src in ROOT.glob('*.php'):
            if not src.name.startswith('db'):
                shutil.copy2(src, site / src.name)
        for name in ('desktop_assets','staff_assets','service_assets'):
            shutil.copytree(ROOT / name, site / name)
        (site / 'tools').mkdir()
        shutil.copy2(ROOT / 'tools/provision-owner.php', site / 'tools/provision-owner.php')
        datadir = '--datadir=' + str(temp / 'database')
        subprocess.run([mysql / 'mysql_install_db.exe', datadir, '--port=' + str(db_port),
                        '--password=' + db_password, '--silent'], check=True, stdout=subprocess.DEVNULL, creationflags=FLAGS)
        db = subprocess.Popen([mysql / 'mysqld.exe', '--no-defaults', '--basedir=' + str(mysql.parent), datadir,
                               '--bind-address=127.0.0.1', '--port=' + str(db_port)], stdout=subprocess.DEVNULL,
                              stderr=subprocess.DEVNULL, creationflags=FLAGS)
        web = None
        try:
            wait_for_server(db, db_port)
            def sql(statement, selected=True):
                cmd = [mysql / 'mysql.exe', '--no-defaults', '-uroot', '-h127.0.0.1', '--port=' + str(db_port),
                       '--protocol=tcp', '--default-character-set=utf8mb4', '-s', '-N']
                if selected:
                    cmd.append('section_test')
                got = subprocess.run(cmd, input=statement.encode(), stdout=subprocess.PIPE, check=True,
                                     env=dict(os.environ, MYSQL_PWD=db_password), creationflags=FLAGS)
                return got.stdout.decode('utf8').strip()
            sql('CREATE DATABASE section_test CHARACTER SET utf8mb4', False)
            sql((ROOT / 'database.sql').read_text(encoding='utf8'))
            migration = '\n'.join(f.read_text(encoding='utf8') for f in sorted((ROOT / 'migrations').glob('*.sql')))
            sql(migration)
            sql(migration)
            dsn = f'mysql:host=127.0.0.1;port={db_port};dbname=section_test;charset=utf8mb4'
            (site/'db2.php').write_text(
                f"<?php $pdo=new PDO({json.dumps(dsn)},'root',{json.dumps(db_password)},"
                "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);",
                encoding='utf8')
            def approve(uid, master=False):
                cmd = [php, site / 'tools/provision-owner.php', f'--user-id={uid}', '--password-stdin']
                if master:
                    cmd.append('--master')
                subprocess.run(cmd,input=(password+'\n').encode(),check=True,stdout=subprocess.DEVNULL,creationflags=FLAGS)
            hashed = subprocess.check_output([php, '-r', 'echo password_hash($argv[1],PASSWORD_DEFAULT);',password]).decode()
            sql(f"INSERT INTO users(id,full_name,email,phone,password,role) VALUES(2101,'Иесі','owner@qa.invalid','1','{hashed}','client')")
            approve(2101)
            port = unused_port()
            web = subprocess.Popen([php, '-d', f'session.save_path={sessions}', '-S', f'127.0.0.1:{port}', '-t', site],
                                   stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,creationflags=FLAGS)
            wait_for_server(web,port)
            yield f'http://127.0.0.1:{port}', password, hashed, approve, sql
        finally:
            if web:
                web.terminate()
                web.wait(15)
            db.terminate()
            db.wait(15)


def login(ctx, host, name, password):
    resp = ctx.request.post(host + '/login2.php',form={'email':name+'@qa.invalid','password':password},max_redirects=0)
    assert resp.status == 302, (name,resp.status)


def seed(sql, hashed, approve):
    sql(f"""INSERT INTO users(id,full_name,email,phone,password,role) VALUES
        (2102,'Шебер Әсия','master@qa.invalid','2','{hashed}','client'),
        (2103,'Клиент Әсет','client@qa.invalid','3','{hashed}','client'),
        (2104,'Ескі клиент','legacy@qa.invalid','4','{hashed}','user'),
        (2105,'Рұқсатсыз шебер','unapproved@qa.invalid','5','{hashed}','master')""")
    approve(2102, True)
    sql("""INSERT INTO requests(id,client_id,master_id,device,problem,status,agreed_price) VALUES
        (1101,2103,2102,'Қызыл құрылғы','Заряд алмайды','Жаңа',15000),
        (1102,2104,2102,'Көк құрылғы','Экран сынған','Дайын',3210.50),
        (1103,2103,2102,'Сары құрылғы','Пернетақта','Клиентке берілді',4200.25),
        (1104,2103,2102,'Жасыл құрылғы','Батырма сынған','Жөнделуде',555),
        (1105,2103,2102,'Күлгін құрылғы','Шу шығады','Р”Р°Р№С‹РЅ',100.75);
        INSERT INTO repair_service_details(request_id,qr_token,booking_at,delivery_method,courier_status,received_at,
            warranty_part,warranty_terms,warranty_until,warranty_issued_at) VALUES
        (1101,REPEAT('a',64),CONCAT(CURRENT_DATE+INTERVAL 3 DAY,' 15:30:00'),'courier','requested',NULL,'','',NULL,NULL),
        (1102,REPEAT('b',64),NULL,'dropoff',NULL,NOW(),'Экран','Ауыстыру кепілдігі',CURRENT_DATE+INTERVAL 60 DAY,NOW());
        INSERT INTO repair_service_details(request_id,qr_token,warranty_parent_id) VALUES(1104,REPEAT('c',64),1102);
        INSERT INTO admin_logs(admin_id,action_text) VALUES(2101,'Сынақ журналының жазбасы');
        INSERT INTO inventory(name,quantity,target_quantity,price) VALUES
        ('Әйнек модулі',2,5,1250.50),('Бұранда жинағы',7,4,300.25),('Батырма',5,NULL,0.10);""")


def report(page, host, section, suffix=''):
    response = page.goto(host + REPORT + section + suffix)
    assert response.status == 200, (section,response.status)
    assert 'no-store' in response.headers.get('cache-control',''), section
    paper = page.locator('main.watermarked')
    expect(paper.locator('h1')).to_be_visible()
    assert paper.locator('.paper-mark').count()==1, section
    expect(page.locator('#print-report')).to_be_visible()
    assert not re.search(r'(Fatal error|Warning:|SQLSTATE|Uncaught)',page.locator('body').inner_text()),section
    return paper


def number(cell):
    return Decimal(re.sub(r'[\s₸\u00a0\u202f]', '',cell.removesuffix('дана')).replace(',', '.'))


def data_row(paper, label):
    row=paper.locator('.report-table tbody tr').filter(has_text=label)
    assert row.count()==1,(label,row.count())
    return [text.strip() for text in row.locator('td').all_inner_texts()]


def assert_totals(paper, expected):
    values=dict(zip(paper.locator('.report-metrics dt').all_inner_texts(),paper.locator('.report-metrics dd').all_inner_texts()))
    for label,value in expected.items():
        assert label in values and number(values[label])==Decimal(str(value)), (label,value,values)


def check_populated(page, host, sql):
    found_titles=set()
    for name in SECTIONS:
        paper=report(page,host,name)
        found_titles.add(paper.locator('h1').inner_text())
        text=paper.inner_text()
        assert 'a'*64 not in text and 'b'*64 not in text, name
        if name=='dashboard': assert_totals(paper,{'Барлық тапсырыс':5,'Жаңа тапсырыс':1,'Аяқталған тапсырыс':3})
        if name in ('orders','service_orders'):
            for item in ('Қызыл құрылғы','Көк құрылғы','Сары құрылғы','Жасыл құрылғы','Күлгін құрылғы'):
                assert item in text,(name,item)
        if name=='orders':
            assert data_row(paper,'RP-1101')[-1] == 'Баға есептелуде'
            sql('UPDATE requests SET agreed_price=0 WHERE id=1101')
            try:
                assert data_row(report(page,host,name),'RP-1101')[-1] == 'Баға есептелуде'
            finally:
                sql('UPDATE requests SET agreed_price=15000 WHERE id=1101')
        if name=='masters': assert 'Шебер Әсия' in text and 'Рұқсатсыз шебер' not in text
        if name=='clients': assert 'Ескі клиент' in text and 'Клиент Әсет' in text
        if name=='finance':
            assert_totals(paper,{'Аяқталған тапсырыс':3,'Келісілген сома':'7511.50'})
            for item in ('Көк құрылғы','Сары құрылғы','Күлгін құрылғы'): assert item in text
            assert 'Қызыл құрылғы' not in text and 'Жасыл құрылғы' not in text
        if name=='stages': assert 'Жаңа' in text and 'Дайын' in text and 'Р”Р°Р№С‹РЅ' not in text
        if name=='notifications': assert 'Әйнек модулі' in text and 'Бұранда жинағы' not in text
        if name=='logs': assert 'Сынақ журналының жазбасы' in text
        if name=='inventory':
            row=data_row(paper,'Әйнек модулі')
            assert [number(s) for s in row[1:]]==list(map(Decimal,['2','5','3','1250.50','2501','3751.50'])),row
            assert 'Бұранда жинағы' in text and 'Батырма' in text
            assert_totals(paper,{'Бөлшек түрлері':3,'Қолдағы қор':14,'Қордың жалпы құны':'4603.25','Сатып алу қажет':3})
        if name=='purchase':
            row=data_row(paper,'Әйнек модулі')
            assert [number(s) for s in row[1:]]==list(map(Decimal,['2','5','3','1250.50','3751.50'])),row
            assert 'Бұранда жинағы' not in text and 'Батырма' not in text
            assert_totals(paper,{'Толықтырылатын атау':1,'Сатып алу қажет':3,'Сатып алу сомасы':'3751.50'})
        if name=='courier': assert 'Қызыл құрылғы' in text and 'Көк құрылғы' not in text
        if name=='intake': assert 'Көк құрылғы' in text and 'Қызыл құрылғы' not in text
        if name=='warranty': assert 'Көк құрылғы' in text and 'Қызыл құрылғы' not in text
    assert len(found_titles)==len(SECTIONS),found_titles
    scheduled=sql('SELECT CURRENT_DATE+INTERVAL 3 DAY')
    paper=report(page,host,'schedule','&day='+scheduled)
    assert 'Қызыл құрылғы' in paper.inner_text() and '15:30' in paper.inner_text()
    paper=report(page,host,'warranty','&parent=1102')
    assert 'Жасыл құрылғы' in paper.inner_text() and 'Көк құрылғы' not in paper.inner_text()
    print('PASS fifteen owner reports, UTF-8 detail rows and independently calculated stock/finance totals',flush=True)


def check_links(page, host, sql):
    page.goto(host+'/admin2.php?page=reports')
    hrefs=page.locator('.report-index a[href*="admin_report.php?"]').evaluate_all('(links)=>links.map(a=>a.href)')
    assert len(hrefs)==len(SECTIONS) and {parse_qs(urlsplit(h).query)['section'][0] for h in hrefs}==set(SECTIONS)
    scheduled=sql('SELECT CURRENT_DATE+INTERVAL 3 DAY')
    for section in SECTIONS:
        if section in ('service_orders','schedule','courier','intake','warranty'):
            view='orders' if section=='service_orders' else section
            page.goto(host+'/staff_service.php?view='+view+('&day='+scheduled if view=='schedule' else ''))
        else:
            page.goto(host+'/admin2.php?page='+('inventory' if section=='purchase' else section))
        link=page.locator('a[href*="admin_report.php?section='+section+'"]').first
        expect(link).to_be_visible()
        if section=='schedule':
            assert parse_qs(urlsplit(link.get_attribute('href')).query)['day']==[scheduled]
    page.goto(host+'/admin2.php?page=inventory')
    page.locator('a[href*="admin_report.php?section=purchase"]').first.click()
    expect(page.locator('body')).to_have_attribute('data-section','purchase')
    page.get_by_role('link',name='Бөлімге оралу',exact=False).click()
    expect(page.locator('#stock-add')).to_be_visible()
    print('PASS report directory, contextual links from all sections, dated schedule and purchase return navigation',flush=True)


def access_checks(browser, owner, host, password):
    for name in ('anonymous','client','master'):
        with browser.new_context() as visitor:
            if name!='anonymous':
                login(visitor,host,name,password)
            for section in SECTIONS:
                response=visitor.request.get(host+REPORT+section,max_redirects=0)
                assert response.status==404, (name,section,response.status)
                assert 'Қызыл құрылғы' not in response.text()
    for suffix in ('unknown','inventory%5B%5D',''):
        assert owner.request.get(host+REPORT+suffix,max_redirects=0).status==404
    assert owner.request.get(host+REPORT+'schedule&day=not-a-date').status==422
    assert owner.request.get(host+REPORT+'warranty&parent=-1').status==422
    print('PASS anonymous, client, master and invalid section scope across every report',flush=True)


def check_stock(page, owner, host, sql, name_column):
    url=host+'/admin2.php?page=inventory'
    page.goto(url)
    form=page.locator('#stock-add')
    label='Сынақ '+name_column
    for field,value in dict(item_name=label,quantity='2',target_quantity='6',price='777.75').items():
        form.locator('[name='+field+']').fill(value)
    duplicate=form.evaluate('form=>Object.fromEntries(new FormData(form))')
    def submit(form):
        with page.expect_response(lambda res:res.request.method=='POST' and '/admin2.php' in res.url) as received:
            form.locator('button[type=submit], button:not([type])').last.click()
        assert received.value.status==303,received.value.status
        page.wait_for_load_state('domcontentloaded')
    submit(form)
    uid=int(sql(f"SELECT id FROM inventory WHERE {name_column}='{label}'"))
    owner.request.post(url,form=duplicate,max_redirects=0)
    assert sql(f"SELECT COUNT(*) FROM inventory WHERE {name_column}='{label}'")=='1'
    def fields():
        return sql('SELECT quantity,COALESCE(CAST(target_quantity AS SIGNED),-1),price FROM inventory WHERE id='+str(uid)).split('\t')
    assert fields()==['2','6','777.75']
    heavy=data_row(report(page,host,'purchase'),label)
    assert number(heavy[-1])==Decimal('3111')
    page.goto(url)
    edit=page.locator('#stock-edit-'+str(uid))
    details=edit.locator('xpath=ancestor::details[1]')
    if details.count() and not edit.is_visible():
        details.locator('summary').click()
    stale=edit.evaluate('form=>Object.fromEntries(new FormData(form))')
    edit.locator('[name=quantity]').fill('12')
    edit.locator('[name=target_quantity]').fill('')
    submit(edit)
    assert fields()==['12','-1','777.75']
    assert label not in report(page,host,'purchase').inner_text()
    page.goto(url)
    stale.update(quantity='19',target_quantity='22')
    assert owner.request.post(url,form=stale,max_redirects=0).status==409
    assert fields()==['12','-1','777.75'], 'stale form overwrote a newer stock edit'
    fresh=page.locator('#stock-edit-'+str(uid)).evaluate('form=>Object.fromEntries(new FormData(form))')
    for invalid,code in ((dict(csrf_token='invalid'),403),(dict(quantity='-1'),422),(dict(price='-0.01'),422),(dict(target_quantity='2.5'),422)):
        assert owner.request.post(url,form=fresh|invalid,max_redirects=0).status==code, invalid
        assert fields()==['12','-1','777.75'],invalid
    response=owner.request.post(url,form=fresh|dict(target_quantity='0'),max_redirects=0)
    assert response.status==303 and fields()==['12','0','777.75']
    page.goto(url)
    delete=page.locator('form').filter(has=page.locator('input[name=action][value=delete_item]')).filter(
        has=page.locator('input[name=id][value="'+str(uid)+'"]'))
    data=delete.evaluate('form=>Object.fromEntries(new FormData(form))')
    res=owner.request.post(url,form=data,max_redirects=0)
    assert res.status==303 and sql('SELECT COUNT(*) FROM inventory WHERE id='+str(uid))=='0'
    print(f'PASS warehouse {name_column}: real form add/edit, buying list, unknown/zero targets, stale writes, validation, CSRF and deletion',flush=True)


def check_pdf(page, host, sql):
    # Print a table longer than one physical sheet using only fixture rows.
    values=','.join(f"(2103,'Бет тексеру {n:03}','Ұзақ кесте','Жаңа')" for n in range(125))
    sql('INSERT INTO requests(client_id,device,problem,status) VALUES'+values)
    report(page,host,'orders')
    page.evaluate('window.print=()=>{window.testPrintInvoked=true}')
    page.locator('#print-report').click()
    assert page.evaluate('window.testPrintInvoked') is True
    page.emulate_media(media='print')
    expect(page.locator('#print-report')).to_be_hidden()
    pdf=PdfReader(io.BytesIO(page.pdf(format='A4',prefer_css_page_size=True,print_background=True)))
    assert len(pdf.pages)>=3
    body=''
    for i,sheet in enumerate(pdf.pages,1):
        marks=[]
        def visit(text, cm, tm, font, size):
            if 'RepairPro' in text and (size>=40 or abs(cm[1])+abs(cm[2])>.15):
                marks.append(text)
        content=sheet.extract_text(visitor_text=visit)
        assert marks,(i,'missing large or rotated watermark')
        assert 'Басып шығару / PDF' not in content
        body+=content
    assert 'Бет тексеру 000' in body and 'Бет тексеру 124' in body
    print(f'PASS real printable PDF on {len(pdf.pages)} pages, repeated watermark, first and last records, hidden toolbar',flush=True)
    page.emulate_media(media='screen')


def run(args):
    with fixture(args) as (host,password,hashed,approve,sql), sync_playwright() as p:
        browser=p.chromium.launch(executable_path=args.chrome)
        try:
            with browser.new_context() as owner:
                login(owner,host,'owner',password)
                page=owner.new_page()
                for section in SECTIONS:
                    paper=report(page,host,section)
                    assert paper.locator('.report-empty').count()==1,section
                    if section=='finance': assert_totals(paper,{'Келісілген сома':0})
                print('PASS all fifteen owner reports have explicit empty states',flush=True)
                seed(sql,hashed,approve)
                access_checks(browser,owner,host,password)
                check_populated(page,host,sql)
                check_links(page,host,sql)
                check_stock(page,owner,host,sql,'name')
                sql('ALTER TABLE inventory CHANGE COLUMN name item_name VARCHAR(150) NOT NULL')
                check_stock(page,owner,host,sql,'item_name')
                check_pdf(page,host,sql)
                sql('ALTER TABLE requests CHANGE COLUMN device device_type VARCHAR(150) NOT NULL, CHANGE COLUMN problem description TEXT NOT NULL')
                for section in ('orders','finance','service_orders'):
                    assert 'Көк құрылғы' in report(page,host,section).inner_text()
                print('PASS legacy request column names render in owner, finance and service reports',flush=True)
        finally:
            browser.close()


if __name__=='__main__':
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--mysql-bin',type=Path,required=True)
    parser.add_argument('--php',type=Path,required=True)
    parser.add_argument('--chrome',default='C:/Program Files/Google/Chrome/Application/chrome.exe')
    run(parser.parse_args())
