"""Run isolated HTTP checks with XAMPP's MariaDB 10.4 and PHP 8.2+ on Windows.

    py check_api_windows.py --mysql-bin C:/xampp/mysql/bin --php C:/xampp/php/php.exe

Add --flutter C:/flutter/bin/flutter.bat to run the native Flutter HTTP client
against this same fixture. Run flutter pub get in mobile/ first.

Starts temporary loopback services, imports the repository schema, and discards all
fixture accounts and storage when the test finishes. Requires only Python 3.
"""
import argparse
from concurrent.futures import ThreadPoolExecutor
import datetime
import http.cookiejar
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request


parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--mysql-bin', type=Path, required=True)
parser.add_argument('--php', type=Path, required=True)
parser.add_argument('--flutter', type=Path)
args = parser.parse_args()
repo = Path(__file__).resolve().parents[2]
mysql_bin = args.mysql_bin.resolve()
php_exe = args.php.resolve()
php = [php_exe, '-n', '-d', 'opcache.enable=0', '-d',
       'extension_dir=' + str(php_exe.parent / 'ext'), '-d', 'extension=pdo_mysql']
checks = []

def port():
    with socket.socket() as probe:
        probe.bind(('127.0.0.1', 0))
        return probe.getsockname()[1]

def wait_port(process, number):
    deadline = time.monotonic() + 20
    while time.monotonic() < deadline:
        if process.poll() is not None:
            raise RuntimeError('Temporary process exited with ' + str(process.returncode))
        try:
            with socket.create_connection(('127.0.0.1', number), timeout=0.3):
                return
        except OSError:
            time.sleep(0.1)
    raise RuntimeError('Temporary process did not start.')

def session():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

def post(label, client, action, status=200, **fields):
    req = urllib.request.Request(url, data=json.dumps(dict(action=action, **fields)).encode(),
                                 headers={'Content-Type':'application/json'})
    try:
        res = client.open(req)
    except urllib.error.HTTPError as e:
        res = e
    with res:
        raw = res.read().decode('utf8')
        assert res.status == status, (label, res.status, raw)
        data = json.loads(raw)
        if action == 'login' and status == 200:
            cookies = [c for c in res.headers.get_all('Set-Cookie', []) if c.startswith('PHPSESSID=')]
            assert len(cookies) == 1 and 'httponly' in cookies[0].lower()
    assert data['ok'] == (status == 200)
    if status != 200:
        assert isinstance(data['error'], str)
    checks.append(label)
    return data

def check_payment_edits(client, fields, sql, dbargs, env):
    def migrate(name):
        sql((repo / 'migrations' / name).read_text(encoding='utf8'))

    def locked(label, ident):
        post(label + ' update denied', client, 'update', 409, id=ident, **dict(fields, problem='Өзгерген ақау'))
        post(label + ' delete denied', client, 'delete', 409, id=ident)

    def request(label):
        result = post(label, client, 'create', **fields)
        return result['requests'][0]['id']

    def row(ident):
        return next(r for r in post('read scoped payment amount', client, 'list')['requests'] if r['id'] == ident)

    migrate('001_repair_service.sql')
    migrate('006_repair_payments.sql')
    selected = request('create before owner price migration')
    sql(f"INSERT INTO repair_payments(request_id,stage,bank) VALUES({selected},'selected','kaspi')")
    locked('pre-007 bank choice', selected)
    issued = request('create pre-007 invoice')
    sql(f"""INSERT INTO repair_payment_links(request_id,bank,amount,invoice_url,url_hash,issued_by)
            VALUES({issued},'kaspi',100,'https://example.invalid/receipt',UNHEX(SHA2('invoice',256)),1)""")
    locked('issued pre-007 invoice', issued)
    migrate('007_owner_acceptance.sql')
    pending = request('create before owner sets price')
    sql(f'UPDATE requests SET agreed_price=750 WHERE id={pending}')
    assert row(pending)['agreed_price'] == 0
    post('unapproved estimate allows fault update', client, 'update', id=pending, agreed_price=888, **fields)
    assert b'750.00' in sql(f'SELECT agreed_price FROM requests WHERE id={pending}')

    # A quote committed while a stale client edit waits must win the request row lock.
    with subprocess.Popen([mysql_bin / 'mysql.exe', *dbargs, '--batch', '--skip-column-names',
                           '--unbuffered', 'test_mobile'], env=env, stdin=subprocess.PIPE,
                          stdout=subprocess.PIPE, creationflags=subprocess.CREATE_NO_WINDOW) as owner:
        owner.stdin.write(f"""START TRANSACTION;
            UPDATE requests SET agreed_price=900.50 WHERE id={pending};
            INSERT INTO repair_payments(request_id,price_set_at,owner_price) VALUES({pending},NOW(),900.50);
            SELECT 'locked';
            """.encode())
        owner.stdin.flush()
        assert owner.stdout.readline().strip() == b'locked'
        with ThreadPoolExecutor(max_workers=1) as pool:
            waiting = pool.submit(post, 'stale edit waits for owner quote then fails', client, 'update', 409,
                                  id=pending, **dict(fields, problem='Басқа ақау'))
            try:
                deadline = time.monotonic() + 5
                while b'1' not in sql("""SELECT COUNT(*) FROM information_schema.INNODB_LOCK_WAITS"""):
                    assert not waiting.done() and time.monotonic() < deadline, 'edit did not wait for owner lock'
                    time.sleep(0.05)
            finally:
                owner.stdin.write(b'COMMIT;\nquit\n')
                owner.stdin.flush()
            waiting.result(timeout=8)
    locked('owner-quoted new request', pending)
    result = row(pending)
    assert result['agreed_price'] == 900.50 and result['problem'] == fields['problem'].strip()
    sql(f'UPDATE requests SET agreed_price=999 WHERE id={pending}')
    assert row(pending)['agreed_price'] == 0
    sql(f"UPDATE repair_payments SET stage='submitted',price_set_at=NULL WHERE request_id={pending}")
    locked('submitted payment awaiting manual review', pending)
    sql(f"UPDATE repair_payments SET stage='rejected' WHERE request_id={pending}")
    locked('reviewed payment', pending)
    accepted = request('create accepted request')
    sql(f'UPDATE requests SET accepted_at=NOW() WHERE id={accepted}')
    locked('accepted request', accepted)

with tempfile.TemporaryDirectory(prefix='repairpro-api-') as scratch:
    scratch = Path(scratch)
    site = scratch / 'site'
    sessions = scratch / 'sessions'
    site.mkdir()
    sessions.mkdir()
    shutil.copyfile(repo / 'mobile_api.php', site / 'mobile_api.php')
    dbport, httpport = port(), port()
    secret = secrets.token_hex(20)
    datadir = scratch / 'data'
    dbargs = ['--no-defaults', '--host=127.0.0.1', '--user=root', '--port=' + str(dbport),
              '--protocol=tcp', '--default-character-set=utf8mb4']
    env = dict(os.environ, MYSQL_PWD=secret)
    subprocess.run([mysql_bin / 'mysql_install_db.exe', '--datadir=' + str(datadir),
                    '--password=' + secret, '--port=' + str(dbport), '--silent'], check=True,
                   stdout=subprocess.DEVNULL, creationflags=subprocess.CREATE_NO_WINDOW)
    with open(scratch / 'db.log', 'wb') as dblog, open(scratch / 'php.log', 'wb') as phplog:
        db = subprocess.Popen([mysql_bin / 'mysqld.exe','--no-defaults', '--basedir=' + str(mysql_bin.parent),
                               '--datadir=' + str(datadir), '--bind-address=127.0.0.1',
                               '--port=' + str(dbport), '--console'], stdout=dblog, stderr=dblog,
                              creationflags=subprocess.CREATE_NO_WINDOW)
        web = None
        try:
            wait_port(db, dbport)
            def sql(query, database=True):
                args=[mysql_bin / 'mysql.exe', *dbargs] + (['test_mobile'] if database else [])
                return subprocess.run(args, input=query.encode(), check=True, env=env, stdout=subprocess.PIPE,
                                      creationflags=subprocess.CREATE_NO_WINDOW).stdout
            sql('CREATE DATABASE test_mobile CHARACTER SET utf8mb4;', False)
            sql((repo / 'database.sql').read_text(encoding='utf8'))
            pwd = secrets.token_hex(8)
            pwdhash = subprocess.check_output([*php, '-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', pwd]).decode()
            sql("INSERT INTO users (id,full_name,phone,role,email,password) VALUES " +
                ','.join(f"({i},'Клиент {i}','1','{role}','{i}@example.invalid','{pwdhash}')"
                         for i,role in [(1,'client'),(2,'user'),(3,'master')]) + ';')
            sql("""INSERT INTO requests (id,client_id,device,problem,status,bring_date,agreed_price) VALUES
              (1,1,'Ескі құрылғы','Экран сынған','Жаңа','2020-01-04 14:30:00',0),
              (2,1,'Жөнделген','Экран сынған','Дайын',NULL,23000.50),
              (3,2,'Басқа құрылғы','Экран сынған','Жаңа',NULL,0),
              (4,1,'Күні белгісіз','Экран сынған','Жаңа',NULL,0);""")
            cfg = site / 'db2.php'
            cfg.write_text(f"""\n<?php
            if (session_status() !== PHP_SESSION_ACTIVE) {{session_start();}}
            $pdo=new PDO('mysql:host=127.0.0.1;port={dbport};dbname=test_mobile;charset=utf8mb4','root','{secret}',
              [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
            """, encoding='utf8')
            url = f'http://127.0.0.1:{httpport}/mobile_api.php'
            web = subprocess.Popen([*php, '-d', 'session.save_path=' + str(sessions),
                                    '-S', '127.0.0.1:' + str(httpport), '-t', str(site)],
                                   stdout=phplog, stderr=phplog, creationflags=subprocess.CREATE_NO_WINDOW)
            wait_port(web, httpport)
            if args.flutter:
                flutter_env = dict(os.environ, REPAIRPRO_TEST_ENDPOINT=url,
                                   REPAIRPRO_TEST_EMAIL='1@example.invalid', REPAIRPRO_TEST_PASSWORD=pwd)
                result=subprocess.run([str(args.flutter.resolve()),'test','--no-pub','--reporter','expanded',
                                       'tests_server/native_http_test.dart'],
                                      cwd=repo/'mobile',env=flutter_env,stdout=subprocess.PIPE,
                                      stderr=subprocess.STDOUT,creationflags=subprocess.CREATE_NO_WINDOW)
                print(result.stdout.decode('utf8', errors='replace'),flush=True)
                result.check_returncode()
                requests=(scratch/'php.log').read_text(encoding='utf8',errors='replace').count('POST /mobile_api.php')
                assert requests == 8, ('native HTTP requests observed by PHP',requests)
                print('PASS: native Dart login, list, create, update, list, delete, list, logout; 8 HTTP requests.',flush=True)
            a, b = session(), session()
            post('session required', a,'list',401)
            post('wrong password', a,'login',401,email='1@example.invalid',password='incorrect')
            post('master refused', a,'login',401,email='3@example.invalid',password=pwd)
            info = post('client login', a,'login',email='1@example.invalid',password=pwd)
            assert info['name'] == 'Клиент 1' and {item['id'] for item in info['requests']} == {1,2,4}
            assert next(item for item in info['requests'] if item['id']==2)['agreed_price'] == 23000.50
            info = post('user role login', b,'login',email='2@example.invalid',password=pwd)
            assert [item['id'] for item in info['requests']] == [3]
            post('session list', a,'list')
            today = datetime.date.today()
            fields = dict(device=' Ноутбук ',problem=' Сым істемейді ',bring_date=str(today))
            info = post('create today', a,'create',**fields)
            item = info['requests'][0]
            assert item['device']=='Ноутбук' and item['problem']=='Сым істемейді' and item['status']=='Жаңа'
            assert item['bring_date'] == str(today) + ' 00:00:00' and isinstance(item['id'],int)
            assert set(item) == {'id','device','problem','status','created_at','bring_date','agreed_price'}
            new_id=item['id']
            post('update own request',a,'update',id=new_id,**dict(fields,device='Планшет'))
            post('repeat same update',a,'update',id=new_id,**dict(fields,device='Планшет'))
            for field,bad in [('device','а'),('device','ө'*151),('problem','ақ'),('problem','ө'*1001),
                              ('bring_date',None),('bring_date','2020-01-13'),('bring_date','2030-02-30')]:
                post('reject invalid '+field,a,'create',422,**dict(fields,**{field:bad}))
            post('past date change denied',a,'update',422,id=1,**dict(fields,bring_date='2020-01-05'))
            info=post('retain past appointment',a,'update',id=1,**dict(fields,bring_date='2020-01-04'))
            assert next(x for x in info['requests'] if x['id']==1)['bring_date']=='2020-01-04 14:30:00'
            info=post('retain legacy null appointment',a,'update',id=4,**dict(fields,bring_date=None))
            assert next(x for x in info['requests'] if x['id']==4)['bring_date'] is None
            for name, ident in [('other owner',3),('finished',2)]:
                post(name+' update denied',a,'update',409,id=ident,**fields)
                post(name+' delete denied',a,'delete',409,id=ident)
            post('create future appointment',b,'create',**dict(fields,bring_date=str(today+datetime.timedelta(days=1))))
            info=post('delete',a,'delete',id=new_id)
            assert not any(x['id']==new_id for x in info['requests'])
            post('after deletion',a,'delete',409,id=new_id)
            post('logout',a,'logout')
            post('signed-out access denied',a,'list',401)
            sql("UPDATE users SET role='master' WHERE id=2")
            post('role revoked',b,'list',401)
            sql("ALTER TABLE requests CHANGE device device_type VARCHAR(150) NOT NULL,"
                " CHANGE problem description TEXT NOT NULL")
            info=post('web schema login and list',a,'login',email='1@example.invalid',password=pwd)
            assert {item['id'] for item in info['requests']} == {1,2,4}
            info=post('web schema create',a,'create',**dict(fields,device='Принтер'))
            item=info['requests'][0]
            assert item['device']=='Принтер' and 'device_type' not in item and 'description' not in item
            info=post('web schema update',a,'update',id=item['id'],**dict(fields,device='Принтер 2'))
            assert info['requests'][0]['device']=='Принтер 2'
            info=post('web schema delete',a,'delete',id=item['id'])
            assert item['id'] not in [row['id'] for row in info['requests']]
            sql("ALTER TABLE requests ADD COLUMN device VARCHAR(150) NULL, ADD COLUMN problem TEXT NULL;"
                "UPDATE requests SET device='Канондық атау',problem='Канондық ақау';")
            info=post('both column pairs prefer database.sql',a,'list')
            assert all(row['device']=='Канондық атау' and row['problem']=='Канондық ақау' for row in info['requests'])
            sql("ALTER TABLE requests DROP COLUMN device, DROP COLUMN problem")
            # The Android app remains a client portal when ownership is explicitly added to an existing client.
            sql("INSERT INTO users (id,full_name,phone,role,email,password) VALUES "
                f"(5,'Buyer','','client','5@example.invalid','{pwdhash}'),"
                f"(6,'Admin','','admin','6@example.invalid','{pwdhash}')")
            candidate, successor = session(), session()
            post('standalone DB refuses admin',successor,'login',401,email='6@example.invalid',password=pwd)
            post('ordinary buyer before nomination',candidate,'login',email='5@example.invalid',password=pwd)
            sql((repo/'migrations/003_owner_access.sql').read_text(encoding='utf8'))
            sql("INSERT INTO repair_staff_access(user_id,role,grant_key) VALUES(6,'admin',REPEAT('a',64))")
            post('old owner registry refuses admin on mobile',successor,'login',401,email='6@example.invalid',password=pwd)
            sql('DELETE FROM repair_staff_access WHERE user_id=6')
            sql((repo/'migrations/004_owner_mobile_client.sql').read_text(encoding='utf8'))
            (site/'tools').mkdir()
            provision=site/'tools/provision-owner.php'
            shutil.copyfile(repo/'tools/provision-owner.php',provision)
            def issue(options,new_password=None):
                params=[php_exe, provision, *options]
                if new_password is not None: params.append('--password-stdin')
                subprocess.run(params,input=((new_password or '')+'\n').encode(),stdout=subprocess.PIPE,check=True,
                               creationflags=subprocess.CREATE_NO_WINDOW)
            issue(['--user-id=5','--keep-client-password'])
            post('buyer must refresh previous mobile login',candidate,'list',401)
            info=post('nominated client signs in on Android with original password',candidate,'login',email='5@example.invalid',password=pwd)
            assert info['requests']==[]
            own=post('nominated client creates own request',candidate,'create',**fields)['requests']
            assert len(own)==1 and own[0]['id'] not in [1,2,3,4]
            post('nominated client cannot change other customer request',candidate,'update',409,id=1,**fields)
            post('nominated client cannot delete other customer request',candidate,'delete',409,id=1)
            new_password=secrets.token_hex(16)
            issue(['--user-id=5'],new_password)
            post('rotated owner requires new mobile login',candidate,'list',401)
            info=post('rotated former client retains own-only mobile portal',candidate,'login',email='5@example.invalid',password=new_password)
            assert [r['id'] for r in info['requests']]==[own[0]['id']]
            issue(['--user-id=6','--replace-owner-id=5'],new_password)
            post('transfer ends former grant mobile session',candidate,'list',401)
            post('ordinary successor owner has no mobile authorization',successor,'login',401,email='6@example.invalid',password=new_password)
            check_payment_edits(a, fields, sql, dbargs, env)
            cfg.write_text("<?php die('fixture database error with private details');",encoding='utf8')
            assert post('db2 early exit hidden',a,'list',500)['error']=='Сервиске қосылу мүмкін болмады.'
            print('PASS:',len(checks),'HTTP checks;',', '.join(checks))
        finally:
            if web:
                web.terminate()
                web.wait(timeout=10)
            if db.poll() is None:
                subprocess.run([mysql_bin/'mysqladmin.exe',*dbargs,'shutdown'],env=env,
                               creationflags=subprocess.CREATE_NO_WINDOW,timeout=10,check=False,stderr=subprocess.DEVNULL)
                db.wait(timeout=15)
