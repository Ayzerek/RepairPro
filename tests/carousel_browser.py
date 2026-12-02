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
import time
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

from playwright.sync_api import sync_playwright


def swipe_left(page, track):
    track.scroll_into_view_if_needed()
    bounds = track.bounding_box()
    x = round(bounds['x'] + bounds['width'] * .75)
    y = round(bounds['y'] + bounds['height'] * .48)
    touch = page.context.new_cdp_session(page)
    try:
        touch.send('Input.dispatchTouchEvent', {'type': 'touchStart', 'touchPoints': [{'x': x, 'y': y}]})
        for distance in (25, 60, 115):
            touch.send('Input.dispatchTouchEvent', {'type': 'touchMove', 'touchPoints': [{'x': x-distance, 'y': y}]})
        touch.send('Input.dispatchTouchEvent', {'type': 'touchEnd', 'touchPoints': []})
    finally:
        touch.detach()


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
    swipe_left(page, track)
    current(1)
    assert page.url == target
    assert page.locator('.rp-slide-announcement').inner_text().startswith('2 / 3')
    if is_login:
        assert page.locator('.rp-wordmark').count() == 1
        assert page.locator('input[name=email]').is_visible()
    else:
        assert page.locator('.rp-slide-link').evaluate_all('(links) => links.map(a => a.getAttribute("href"))') == [
            'client_service.php', 'client_service.php?delivery=courier', 'client_service.php?tab=requests']


def clocked_carousel(page, target):
    page.clock.install(time='2026-04-15T10:00:00Z')
    page.clock.pause_at('2026-04-15T10:00:01Z')
    page.goto(target)
    root = page.locator('[data-rp-carousel][data-ready]')
    root.wait_for()
    page.mouse.move(0, 0)
    return root


def active(root):
    dot = root.locator('[data-slide][aria-current=true]')
    assert dot.count() == 1
    return int(dot.get_attribute('data-slide'))


def wait_for_snap(root, index):
    # Chromium's native smooth scrolling uses the compositor clock. Let the
    # visible slide settle before jumping the page's separate timer clock.
    end = time.monotonic() + 3
    while time.monotonic() < end:
        if root.locator('.rp-carousel-track').evaluate("""(track, i) => {
            const card = track.children[i];
            const goal = Math.max(0, Math.min(card.offsetLeft + (card.offsetWidth - track.clientWidth)/2,
                track.scrollWidth - track.clientWidth));
            return Math.abs(track.scrollLeft - goal) < 2;
        }""", index):
            return
        time.sleep(.02)
    raise AssertionError(f'Native scroll did not reach card {index + 1}.')


def set_visibility(page, hidden):
    # Headless Chromium has no physical tab switch. Supply the Page Visibility
    # API's public state plus event; all carousel timers still run normally.
    page.evaluate("""hidden => {
        Object.defineProperty(document, 'hidden', {configurable:true, get:() => hidden});
        Object.defineProperty(document, 'visibilityState', {configurable:true, get:() => hidden ? 'hidden' : 'visible'});
        document.dispatchEvent(new Event('visibilitychange'));
    }""", hidden)


def check_rotation(page, target):
    root = clocked_carousel(page, target)
    track = root.locator('.rp-carousel-track')
    pause = root.get_by_role('button', name='Автоматты ауысуды кідірту')
    play = root.get_by_role('button', name='Автоматты ауысуды қосу')
    status = root.get_by_role('status')
    initial_message = status.text_content()
    assert pause.is_visible()
    for expected in (0, 1, 2):
        page.clock.fast_forward(5900)
        assert active(root) == expected
        page.clock.fast_forward(100)
        assert active(root) == (expected + 1) % 3
        wait_for_snap(root, (expected + 1) % 3)
    assert status.text_content() == initial_message, 'Automatic movement should be silent.'

    def full_interval_after_resume():
        start = active(root)
        page.clock.fast_forward(5900)
        assert active(root) == start
        page.clock.fast_forward(100)
        assert active(root) == (start + 1) % 3
        wait_for_snap(root, (start + 1) % 3)

    for hold, release in (
        (lambda: track.hover(), lambda: page.mouse.move(0, 0)),
        (lambda: track.focus(), lambda: track.blur()),
        (lambda: set_visibility(page, True), lambda: set_visibility(page, False)),
    ):
        page.clock.fast_forward(2500)
        start = active(root)
        hold()
        page.clock.fast_forward(8100)
        assert active(root) == start
        release()
        full_interval_after_resume()

    if root.locator('.rp-slide-link').count():
        link = root.locator('.rp-slide[aria-hidden=false] a')
        link.focus()
        start = active(root)
        page.clock.fast_forward(8100)
        assert active(root) == start, 'Do not move the currently focused service card.'
        link.blur()
        full_interval_after_resume()

    # Keyboard users can stop the timer, leave, switch tabs, return, and restart it.
    pause.focus()
    page.keyboard.press('Space')
    assert play.is_visible()
    play.blur()
    track.hover()
    page.mouse.move(0, 0)
    set_visibility(page, True)
    set_visibility(page, False)
    start = active(root)
    page.clock.fast_forward(8100)
    assert active(root) == start
    play.focus()
    page.keyboard.press('Enter')
    assert pause.is_visible()
    assert pause.evaluate('e => document.activeElement === e')
    full_interval_after_resume()

    pause.click()
    assert play.is_visible()
    play.click()
    assert pause.evaluate("e => e.matches(':hover') && document.activeElement === e")
    full_interval_after_resume()
    track.hover()
    start = active(root)
    page.clock.fast_forward(8100)
    assert active(root) == start
    page.mouse.move(0, 0)
    full_interval_after_resume()


def check_reduced_motion(page, target):
    root = clocked_carousel(page, target)
    play = root.get_by_role('button', name='Автоматты ауысуды қосу')
    assert play.is_visible()
    page.clock.fast_forward(8100)
    assert active(root) == 0
    root.locator('[data-step="1"]').click()
    track = root.locator('.rp-carousel-track')
    assert active(root) == 1
    assert track.evaluate('e => Math.abs(e.scrollLeft-e.clientWidth)<3')
    swipe_left(page, track)
    assert active(root) == 2 and page.url == target
    assert root.get_by_role('status').text_content().startswith('3 / 3')
    page.mouse.move(0, 0)
    page.evaluate('document.activeElement.blur()')
    page.clock.fast_forward(8100)
    assert active(root) == 2
    play.focus()
    page.keyboard.press('Enter')
    page.clock.fast_forward(6000)
    assert active(root) == 0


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
                    with browser.new_context(viewport={'width':1280,'height':850}) as ctx:
                        check_rotation(ctx.new_page(), url + '/' + name + '.html')
                    print(f'PASS {name}: silent six-second cycle; hover, focus, hidden tab, pause and resume')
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
                with browser.new_context(reduced_motion='reduce', has_touch=True, viewport={'width':375,'height':740}) as ctx:
                    check_reduced_motion(ctx.new_page(), url + '/login.html')
                print('PASS Reduced motion: steady by default, instant manual navigation, touch swipe and explicit play')
                browser.close()
        finally:
            httpd.shutdown()
            httpd.server_close()
            thread.join()


if __name__ == '__main__':
    main()
