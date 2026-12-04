"""Run the five browser-service integration scenarios on a private disposable MariaDB.

    py tests/run_web_service_windows.py --mysql-bin C:/xampp/mysql/bin --php C:/xampp/php/php.exe
"""
import argparse
import concurrent.futures
import os
from pathlib import Path
import secrets
import socket
import subprocess
import tempfile
import time

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--mysql-bin', required=True, type=Path)
parser.add_argument('--php', required=True, type=Path)
args=parser.parse_args()
mysql=args.mysql_bin.resolve()
php=args.php.resolve()
root=Path(__file__).resolve().parents[1]
script=root/'tests/repair_service_test.php'
with socket.socket() as probe:
    probe.bind(('127.0.0.1',0))
    port=probe.getsockname()[1]
password=secrets.token_hex(20)
database='repairpro_service_test_'+secrets.token_hex(6)
env=dict(os.environ, MYSQL_PWD=password,REPAIR_TEST_PASSWORD=password,
         REPAIR_TEST_DSN=f'mysql:host=127.0.0.1;port={port};dbname={database};charset=utf8mb4')
db_args=['--no-defaults','--host=127.0.0.1','--user=root','--protocol=tcp','--port='+str(port),
         '--default-character-set=utf8mb4']
def run(argv,**kwargs):
    return subprocess.run(argv,env=env,check=True,creationflags=subprocess.CREATE_NO_WINDOW,**kwargs)
with tempfile.TemporaryDirectory(prefix='repairpro-web-service-') as tmp:
    php_args=[php,'-n','-d','extension_dir='+str(php.parent/'ext'),'-d','extension=pdo_mysql',
              '-d','session.save_path='+tmp]
    php_cmd=[*php_args,script]
    data=Path(tmp)/'data'
    run([mysql/'mysql_install_db.exe','--datadir='+str(data),'--password='+password,
         '--port='+str(port),'--silent'],stdout=subprocess.DEVNULL)
    with open(Path(tmp)/'maria.log','wb') as log:
        process=subprocess.Popen([mysql/'mysqld.exe','--no-defaults','--basedir='+str(mysql.parent),
                                  '--datadir='+str(data),'--tmpdir='+tmp,'--bind-address=127.0.0.1','--port='+str(port),'--console'],
                                 stdout=log,stderr=log,creationflags=subprocess.CREATE_NO_WINDOW)
        try:
            deadline=time.monotonic()+25
            while process.poll() is None:
                try:
                    with socket.create_connection(('127.0.0.1',port),timeout=.25):
                        break
                except OSError:
                    if time.monotonic()>=deadline: raise RuntimeError('MariaDB startup timeout')
                    time.sleep(.1)
            if process.poll() is not None: raise RuntimeError('MariaDB did not start')
            run([mysql/'mysql.exe',*db_args,'-e',f'CREATE DATABASE {database} CHARACTER SET utf8mb4'])
            ddl=(root/'database.sql').read_bytes()
            migration=b'\n'.join(f.read_bytes() for f in sorted((root/'migrations').glob('*.sql')))
            run([mysql/'mysql.exe',*db_args,database],input=ddl+b'\n'+migration+b'\n'+migration)
            print('PASS migration applied twice to the unchanged repository schema',flush=True)
            owner_test=run([*php_args,root/'tests/owner_access_test.php'],stdout=subprocess.PIPE)
            print(owner_test.stdout.decode('utf8'),end='',flush=True)
            verified = subprocess.run(php_cmd,env=env,stdout=subprocess.PIPE,creationflags=subprocess.CREATE_NO_WINDOW)
            print(verified.stdout.decode('utf8'),end='',flush=True)
            verified.check_returncode()
            with concurrent.futures.ThreadPoolExecutor(max_workers=2) as parallel:
                def race(user):
                    return run([*php_cmd,'race',str(user)],stdout=subprocess.PIPE).stdout.decode()
                results=list(parallel.map(race,[1,2]))
            assert results.count('conflict')==1 and sum(r.startswith('winner:') for r in results)==1,results
            print(run([*php_cmd,'race-check'],stdout=subprocess.PIPE).stdout.decode('utf8'),end='',flush=True)
            with concurrent.futures.ThreadPoolExecutor(max_workers=2) as parallel:
                def claim(_):
                    return run([*php_cmd,'claim-race'],stdout=subprocess.PIPE).stdout.decode()
                results=list(parallel.map(claim,range(2)))
            assert results.count('conflict')==1 and sum(r.startswith('winner:') for r in results)==1,results
            print('PASS concurrent warranty submissions create a single active return')
            pay_database=database+'_payments'
            run([mysql/'mysql.exe',*db_args,'-e',f'CREATE DATABASE {pay_database} CHARACTER SET utf8mb4'])
            env['REPAIR_TEST_DSN']=env['REPAIR_TEST_DSN'].replace(database,pay_database)
            pay_cmd=[*php_args,root/'tests/payment_service_test.php']
            before_gate=b'\n'.join(f.read_bytes() for f in sorted((root/'migrations').glob('*.sql')) if f.name<'007')
            run([mysql/'mysql.exe',*db_args,pay_database],input=ddl+b'\n'+before_gate)
            run([*pay_cmd,'before-upgrade'])
            run([mysql/'mysql.exe',*db_args,pay_database],input=migration+b'\n'+migration)
            verified=subprocess.run(pay_cmd,env=env,stdout=subprocess.PIPE,stderr=subprocess.STDOUT,
                                    creationflags=subprocess.CREATE_NO_WINDOW)
            print(verified.stdout.decode('utf8'),end='',flush=True)
            verified.check_returncode()
            with concurrent.futures.ThreadPoolExecutor(max_workers=2) as parallel:
                def review(action):
                    return run([*pay_cmd,'race',action],stdout=subprocess.PIPE).stdout.decode()
                assert sorted(parallel.map(review,['confirm','reject']))==['conflict','winner']
            print(run([*pay_cmd,'verify-race'],stdout=subprocess.PIPE).stdout.decode('utf8'),end='',flush=True)
        finally:
            if process.poll() is None:
                subprocess.run([mysql/'mysqladmin.exe',*db_args,'shutdown'],env=env,timeout=12,
                               stderr=subprocess.DEVNULL,creationflags=subprocess.CREATE_NO_WINDOW)
                process.wait(timeout=20)
