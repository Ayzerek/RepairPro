"""Run the real customer ticket and staff QR intake pages with disposable MariaDB and synthetic video.

Windows example (requires Python Playwright):
python tests/qr_scanner_browser.py --mysql-bin C:/xampp/mysql/bin --php C:/xampp/php/php.exe
"""
import argparse
import base64
import contextlib
import json
import os
import re
import secrets
import shutil
import subprocess
import tempfile
from pathlib import Path
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

from test_dashboard_stats_windows import FLAGS, ROOT, unused_port, wait_for_server


@contextlib.contextmanager
def isolated_site(args):
    mysql, php = args.mysql_bin.resolve(), args.php.resolve()
    db_port, password = unused_port(), secrets.token_hex(20)
    user_password = secrets.token_hex(16)
    with tempfile.TemporaryDirectory(prefix='repairpro-qr-') as folder:
        temp = Path(folder)
        site, sessions, data = temp / 'site', temp / 'sessions', temp / 'data'
        site.mkdir()
        sessions.mkdir()
        for name in ('login2.php', 'auth_view.php', 'auth.php', 'client_service.php', 'staff_service.php',
                     'repair_service.php', 'courier_tracking.php'):
            shutil.copy2(ROOT / name, site / name)
        for name in ('desktop_assets', 'staff_assets', 'service_assets'):
            shutil.copytree(ROOT / name, site / name)
        (site / 'tools').mkdir()
        shutil.copy2(ROOT / 'tools/provision-owner.php', site / 'tools/provision-owner.php')
        subprocess.run([mysql / 'mysql_install_db.exe', '--datadir=' + str(data), '--port=' + str(db_port),
                        '--password=' + password, '--silent'], check=True, stdout=subprocess.DEVNULL, creationflags=FLAGS)
        db = subprocess.Popen([mysql / 'mysqld.exe', '--no-defaults', '--basedir=' + str(mysql.parent),
                               '--datadir=' + str(data), '--bind-address=127.0.0.1', '--port=' + str(db_port)],
                              stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, creationflags=FLAGS)
        web = None
        try:
            wait_for_server(db, db_port)
            def sql(statement):
                q = subprocess.run([mysql / 'mysql.exe', '--no-defaults', '-uroot', '-h127.0.0.1',
                                    '--port=' + str(db_port), '--default-character-set=utf8mb4', '-N', '-s'],
                                   input=statement.encode(), env=dict(os.environ, MYSQL_PWD=password), check=True,
                                   stdout=subprocess.PIPE, creationflags=FLAGS)
                return q.stdout.decode().strip()
            migrations = '\n'.join(p.read_text(encoding='utf8') for p in sorted((ROOT / 'migrations').glob('*.sql')))
            sql('CREATE DATABASE qr_test CHARACTER SET utf8mb4; USE qr_test;\n' +
                (ROOT / 'database.sql').read_text(encoding='utf8') + '\n' + migrations)
            hashed = subprocess.check_output([php, '-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', user_password]).decode()
            sql(f"""USE qr_test; INSERT INTO users(id,full_name,email,phone,password,role) VALUES
                (6201,'Device owner','owner@example.invalid','1','{hashed}','client'),
                (6202,'Assigned master','master@example.invalid','2','{hashed}','client');
                INSERT INTO requests(id,client_id,master_id,device,problem,status)
                VALUES(6203,6201,6202,'QR test laptop','Synthetic fixture','Жаңа');
                INSERT INTO repair_service_details(request_id,qr_token) VALUES(6203,'{secrets.token_hex(32)}');""")
            dsn = f'mysql:host=127.0.0.1;port={db_port};dbname=qr_test;charset=utf8mb4'
            (site / 'db2.php').write_text(
                f"<?php $pdo=new PDO({json.dumps(dsn)},'root',{json.dumps(password)},"
                "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);", encoding='utf8')
            subprocess.run([php, site / 'tools/provision-owner.php', '--user-id=6202', '--master', '--password-stdin'],
                           input=(user_password+'\n').encode(), check=True, stdout=subprocess.DEVNULL, creationflags=FLAGS)
            port = unused_port()
            web = subprocess.Popen([php, '-d', f'session.save_path={sessions}', '-S', f'127.0.0.1:{port}', '-t', site],
                                   stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, creationflags=FLAGS)
            wait_for_server(web, port)
            yield f'http://127.0.0.1:{port}', user_password
            assert sql('USE qr_test; SELECT received_at IS NULL FROM repair_service_details WHERE request_id=6203;') == '1'
            print('PASS opening a scanned ticket does not mark it received')
        finally:
            if web:
                web.terminate()
                web.wait(15)
            db.terminate()
            db.wait(15)


# The real camera API is never invoked. Unwritten generators model a legitimately opened track
# that never delivers frames, and canvas.captureStream supplies real video pixels to Chromium.
CAMERA = """
(() => {
  const control = window.testCamera = { mode: 'pattern', calls: [], tracks: [], ticket: new Image() };
  const devices = ['virtual-qa','camera-qa'].map((id,i) => ({
    kind:'videoinput', deviceId:id, groupId:id, label:i ? 'Synthetic USB Camera' : 'Synthetic Virtual Camera'
  }));
  Object.defineProperty(navigator.mediaDevices, 'enumerateDevices', {value: async () => devices});
  Object.defineProperty(navigator.mediaDevices, 'getUserMedia', {value: async constraints => {
    control.calls.push(constraints);
    if (control.mode === 'denied') throw new DOMException('Synthetic denial','NotAllowedError');
    const deviceId = constraints.video.deviceId?.exact || devices[0].deviceId;
    let stream;
    if (control.mode === 'empty') {
      stream = new MediaStream([new MediaStreamTrackGenerator({kind:'video'})]);
    } else {
      const canvas = document.createElement('canvas');
      canvas.width=640; canvas.height=480;
      const ctx = canvas.getContext('2d');
      stream=canvas.captureStream(18);
      const timer=setInterval(() => {
        if (stream.getVideoTracks()[0].readyState==='ended') {clearInterval(timer);return;}
        ctx.fillStyle=control.mode==='black' ? '#000' : '#f24725';
        ctx.fillRect(0,0,640,480);
        if(control.mode==='pattern') {ctx.fillStyle='#52b655';ctx.fillRect(320,0,320,480);}
        if(control.mode==='ticket' && control.ticket.complete) ctx.drawImage(control.ticket,120,40,400,400);
      },55);
    }
    const track=stream.getVideoTracks()[0], settings=track.getSettings.bind(track);
    track.getSettings=() => ({...settings(),deviceId});
    control.tracks.push(track);
    return stream;
  }});
})();
"""


def login(context, host, name, password):
    result = context.request.post(host + '/login2.php', form={'email': name + '@example.invalid', 'password': password},
                                  max_redirects=0)
    assert result.status == 302


def ticket_images(ctx, host, password):
    login(ctx, host, 'owner', password)
    page = ctx.new_page()
    page.goto(host + '/client_service.php?id=6203')
    token = page.locator('#qr-value').input_value()
    # Render full-size and screenshot-style real ticket symbols using the same QR provided to the customer.
    return token, page.locator('#ticket-qr').evaluate("""qr => {
      const screen=document.createElement('canvas');screen.width=1080;screen.height=1440;
      const ctx=screen.getContext('2d');ctx.fillStyle='#f5f4ec';ctx.fillRect(0,0,1080,1440);
      ctx.fillStyle='#142e29';ctx.font='48px sans-serif';ctx.fillText('RepairPro · RP-6203',80,160);
      ctx.drawImage(qr,130,455,410,410);
      const blank=document.createElement('canvas'); blank.width=240; blank.height=180;
      return {png:qr.toDataURL(), jpeg:screen.toDataURL('image/jpeg',.9), webp:qr.toDataURL('image/webp',.9),
              blank:blank.toDataURL()};
    }""")


def run_cases(browser, host, password):
    intake = host + '/staff_service.php?view=intake'
    with browser.new_context() as customer:
        token, images = ticket_images(customer, host, password)
    with browser.new_context(viewport={'width': 1120, 'height': 820}) as staff:
        staff.add_init_script(CAMERA)
        login(staff, host, 'master', password)
        page = staff.new_page()
        errors, posts = [], []
        page.on('pageerror', lambda exc: errors.append(str(exc)))
        page.on('request', lambda req: posts.append(req) if req.method == 'POST' else None)
        video, status = page.locator('#qr-preview'), page.locator('#qr-message')
        start, stop = page.locator('#qr-start'), page.locator('#qr-stop')

        def open_intake(mode='pattern'):
            page.goto(intake)
            page.evaluate('mode => testCamera.mode=mode', mode)
            expect(start).to_be_enabled()
            assert page.evaluate('testCamera.calls.length') == 0

        def opened_ticket():
            page.wait_for_url(re.compile(r'staff_service\.php\?view=intake&id=6203$'))
            expect(page.get_by_text('QR test laptop', exact=True).first).to_be_visible()
            expect(page.get_by_role('button', name='Қабылдауды растау')).to_be_visible()
            req = posts[-1]
            assert req.url == intake
            assert req.post_data_json['action'] == 'lookup' and req.post_data_json['code'] == token
            assert req.headers['content-type'].startswith('application/x-www-form-urlencoded')

        open_intake()
        start.click()
        expect(video).to_be_visible()
        page.wait_for_function("""() => {
          const v=document.querySelector('#qr-preview');if(!v.videoWidth)return false;
          const c=document.createElement('canvas');c.width=2;c.height=1;const x=c.getContext('2d');
          x.drawImage(v,0,0,2,1);const p=x.getImageData(0,0,2,1).data;
          return p[0]>p[1]+60 && p[5]>p[4]+60;
        }""")
        page.locator('#qr-camera').select_option('camera-qa')
        page.wait_for_function("testCamera.calls.some(c=>c.video.deviceId?.exact==='camera-qa')")
        expect(video).to_be_visible()
        stop.click()
        expect(video).to_be_hidden()
        assert page.evaluate("testCamera.tracks.every(t=>t.readyState==='ended')")
        print('PASS real patterned frames appear, switching cameras changes deviceId and Stop releases tracks',flush=True)

        open_intake('black')
        start.click()
        expect(status).to_contain_text('жапқыш', timeout=9000)
        expect(status).to_contain_text('қараңғы')
        expect(video).to_be_hidden()
        page.evaluate("""async url => {testCamera.ticket.src=url;await testCamera.ticket.decode();testCamera.mode='ticket'}""",
                      images['png'])
        opened_ticket()
        print('PASS black feed stays hidden, reports the shutter and recovers to decode a real QR',flush=True)

        open_intake('empty')
        start.click()
        expect(start).to_be_enabled(timeout=16000)
        expect(video).to_be_hidden()
        assert page.evaluate("testCamera.tracks.length>0 && testCamera.tracks.every(t=>t.readyState==='ended')")
        expect(status).to_contain_text('бейне келмеді')
        page.evaluate("testCamera.mode='pattern'")
        start.click()
        expect(video).to_be_visible()
        stop.click()
        print('PASS zero-frame stream times out, releases the device and allows a working retry',flush=True)

        open_intake('denied')
        start.click()
        expect(status).to_contain_text('рұқсат бермеді')
        expect(start).to_be_enabled()
        expect(video).to_be_hidden()
        print('PASS permission denial gives a specific message with image fallback available',flush=True)

        def choose_file(kind):
            mime = 'image/' + ('png' if kind == 'blank' else kind)
            with page.expect_file_chooser() as chooser:
                page.locator('#qr-image').click()
            chooser.value.set_files({'name': 'ticket.' + mime.split('/')[1], 'mimeType': mime,
                                     'buffer': base64.b64decode(images[kind].split(',', 1)[1])})
        old_count = len(posts)
        choose_file('blank')
        expect(status).to_contain_text('QR-код табылмады')
        assert page.url == intake and len(posts) == old_count
        for kind in ('png', 'jpeg', 'webp'):
            open_intake()
            choose_file(kind)
            opened_ticket()
        print('PASS local PNG, JPEG screenshot and WebP resolve the real ticket; blank file does not submit',flush=True)
        assert not errors, errors
        assert all(urlsplit(req.url).netloc == urlsplit(host).netloc for req in posts)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--mysql-bin', required=True, type=Path)
    parser.add_argument('--php', required=True, type=Path)
    parser.add_argument('--chrome', default='C:/Program Files/Google/Chrome/Application/chrome.exe')
    args = parser.parse_args()
    with isolated_site(args) as (host, password), sync_playwright() as p:
        browser = p.chromium.launch(executable_path=args.chrome)
        try:
            run_cases(browser, host, password)
        finally:
            browser.close()
