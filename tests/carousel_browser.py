"""Exercise the rendered PHP component in isolated Chromium, with no application database.

Requires Python Playwright, a Chromium installation and PHP CLI.
python tests/carousel_browser.py --php php --chrome /path/to/chrome
"""
import argparse
import functools
import shutil
import subprocess
import tempfile
import threading
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

from playwright.sync_api import sync_playwright


def check_carousel(page, target, is_login):
    page.goto(target)
    page.locator('[data-rp-carousel][data-ready]').wait_for()
    dots = page.locator('.rp-slide-dot')
    track = page.locator('.rp-carousel-track')
    assert dots.count() == 3
    assert page.locator('.rp-slide img').evaluate_all(
        '(images) => images.every(img => img.complete && img.naturalWidth > 0)'
    )

    def current(number):
        page.wait_for_function(
            """n => {
              const track = document.querySelector('.rp-carousel-track');
              const card = track.children[n];
              const goal = Math.max(0, Math.min(card.offsetLeft + (card.offsetWidth - track.clientWidth)/2,
                track.scrollWidth - track.clientWidth));
              return document.querySelector('[aria-current][data-slide]').dataset.slide === String(n)
                && Math.abs(track.scrollLeft - goal) < 3;
            }""", arg=number)
        assert page.locator('.rp-slide[aria-hidden=false]').count() == 1

    current(0)
    page.get_by_role('button', name='Келесі карточка').click()
    current(1)
    track.focus()
    page.keyboard.press('ArrowRight')
    current(2)
    page.keyboard.press('ArrowLeft')
    current(1)
    dots.nth(0).click()
    current(0)
    page.get_by_role('button', name='Алдыңғы карточка').click()
    current(2)
    page.get_by_role('button', name='Келесі карточка').click()
    current(0)

    page.set_viewport_size({'width': 320, 'height': 720})
    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
    track.scroll_into_view_if_needed()
    bounds = track.bounding_box()
    x = round(bounds['x'] + bounds['width'] * .75)
    y = round(bounds['y'] + bounds['height'] * .48)
    touch = page.context.new_cdp_session(page)
    touch.send('Input.dispatchTouchEvent', {'type': 'touchStart', 'touchPoints': [{'x': x, 'y': y}]})
    for distance in (25, 60, 115):
        touch.send('Input.dispatchTouchEvent', {'type': 'touchMove', 'touchPoints': [{'x': x - distance, 'y': y}]})
    touch.send('Input.dispatchTouchEvent', {'type': 'touchEnd', 'touchPoints': []})
    touch.detach()
    current(1)
    assert page.url == target
    assert page.locator('.rp-slide-announcement').inner_text().startswith('2 / 3')
    if is_login:
        assert page.locator('.rp-wordmark').count() == 1
        assert page.locator('input[name=email]').is_visible()
    else:
        assert page.locator('.rp-slide-link').evaluate_all('(links) => links.map(a => a.getAttribute("href"))') == [
            'client_service.php', 'client_service.php?delivery=courier', 'client_service.php?tab=requests']


class QuietHTTP(SimpleHTTPRequestHandler):
    def log_message(self, format, *args):
        pass


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php', default='php')
    parser.add_argument('--chrome', help='Optional Chromium executable path')
    args = parser.parse_args()
    root = Path(__file__).resolve().parents[1]
    with tempfile.TemporaryDirectory() as tmp:
        site = Path(tmp)
        shutil.copytree(root / 'desktop_assets', site / 'desktop_assets')
        for page, script in {
            'login': "$authRegister=false;include 'auth_view.php';",
            'client': """include 'desktop_assets/carousel.php'; echo '<!doctype html><html lang="kk"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="desktop_assets/theme.css"><link rel="stylesheet" href="desktop_assets/carousel.css"><script defer src="desktop_assets/carousel.js"></script><main>'; rpServiceCarousel(false); echo '</main></html>';""",
        }.items():
            (site / (page + '.html')).write_bytes(subprocess.check_output([args.php, '-r', script], cwd=root))
        httpd = ThreadingHTTPServer(('127.0.0.1', 0), functools.partial(QuietHTTP, directory=site))
        thread = threading.Thread(target=httpd.serve_forever, daemon=True)
        thread.start()
        url = 'http://127.0.0.1:' + str(httpd.server_port)
        try:
            with sync_playwright() as engine:
                browser = engine.chromium.launch(executable_path=args.chrome)
                for name in ('login', 'client'):
                    with browser.new_context(viewport={'width': 1280, 'height': 850}, has_touch=True) as ctx:
                        check_carousel(ctx.new_page(), url + '/' + name + '.html', name == 'login')
                    print(f'PASS {name}: images, click, dots, keyboard, wraparound, touch swipe and 320px')
                with browser.new_context(java_script_enabled=False, viewport={'width': 375, 'height': 740}) as ctx:
                    for name in ('login', 'client'):
                        p = ctx.new_page()
                        p.goto(url + '/' + name + '.html')
                        assert not p.locator('.rp-carousel-controls').is_visible()
                        t = p.locator('.rp-carousel-track')
                        assert t.evaluate('e => e.scrollWidth > e.clientWidth')
                        assert p.locator('.rp-slide').count() == 3
                        t.evaluate('e => {e.scrollLeft=e.scrollWidth}')
                        assert t.evaluate('e => e.scrollLeft') > 0
                print('PASS No-JavaScript native horizontal scrolling and all three cards')
                with browser.new_context(reduced_motion='reduce') as ctx:
                    p = ctx.new_page()
                    p.goto(url + '/login.html')
                    p.locator('[data-step="1"]').click()
                    assert p.locator('.rp-carousel-track').evaluate('e => Math.abs(e.scrollLeft-e.clientWidth)<3')
                print('PASS Reduced motion navigates immediately')
                browser.close()
        finally:
            httpd.shutdown()
            httpd.server_close()
            thread.join()


if __name__ == '__main__':
    main()
