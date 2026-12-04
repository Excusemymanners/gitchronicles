"""Mobile check: opens every visitor page at phone width and prints facts.

Usage: python -I scripts/mobile-check.py [base_url] [width] [--audit] [--static]
Fails (exit 1) when a page scrolls sideways. With --audit it also lists the
widest elements, tap targets under 44 px and text under 16 px.
"""
import sys
from playwright.sync_api import sync_playwright

args = [a for a in sys.argv[1:] if not a.startswith('--')]
base = args[0] if args else 'http://127.0.0.1:8064'
width = int(args[1]) if len(args) > 1 else 390
audit = '--audit' in sys.argv
repo = f'{base}/repositories/1'
pages = ['/', '/discover', '/login', '/this-page-does-not-exist',
         '/repositories/1', '/repositories/1/docs', '/repositories/1/docs/readme',
         '/repositories/1/docs/app-actions', '/repositories/1/diagrams',
         '/repositories/1/timeline', '/repositories/1/media',
         '/repositories/1/consulting', '/repositories/1/assistant']

# The static copy (Vercel) has no accounts and no Discover page, and its 404 page is a file, not a route.
if '--static' in sys.argv:
    pages = [p for p in pages if p not in ('/discover', '/login', '/this-page-does-not-exist')] + ['/404.html']

AUDIT_JS = """() => {
  const vw = innerWidth, out = {wide: [], small: [], tiny: 0};
  document.querySelectorAll('body *').forEach(el => {
    const r = el.getBoundingClientRect();
    if (r.width && r.right > vw + 1) {
      let p = el, clipped = false;
      while ((p = p.parentElement)) { const o = getComputedStyle(p).overflowX; if (o !== 'visible' && p.getBoundingClientRect().right <= vw + 1) { clipped = true; break; } }
      if (!clipped) out.wide.push(el.tagName + '.' + String(el.className).slice(0, 60) + ' r=' + Math.round(r.right));
    }
  });
  document.querySelectorAll('a,button,input,select,textarea,[role=button]').forEach(el => {
    const r = el.getBoundingClientRect(), cs = getComputedStyle(el);
    if (!r.width || cs.visibility === 'hidden' || r.top > 4000) return;
    if (r.height < 44 || r.width < 44) {
      if (el.tagName === 'A' && cs.display === 'inline' ) return;
      out.small.push(el.tagName + ' ' + Math.round(r.width) + 'x' + Math.round(r.height) + ' ' + (el.getAttribute('aria-label') || el.textContent || '').trim().slice(0, 24));
    }
  });
  document.querySelectorAll('input,select,textarea').forEach(el => { if (parseFloat(getComputedStyle(el).fontSize) < 16) out.tiny++; });
  return out;
}"""

bad = 0
with sync_playwright() as p:
    b = p.chromium.launch(channel='chrome', headless=True)
    ctx = b.new_context(viewport={'width': width, 'height': 844}, device_scale_factor=1, has_touch=True, is_mobile=True)
    page = ctx.new_page()
    for path in pages:
        page.goto(base + path, wait_until='networkidle')
        page.wait_for_timeout(600)
        sw = page.evaluate('document.documentElement.scrollWidth')
        iw = page.evaluate('innerWidth')
        nav = page.evaluate("document.querySelectorAll('header a, header button, nav a, nav button, main a').length")
        ok = sw <= iw and nav > 0
        bad += 0 if ok else 1
        print(('OK  ' if ok else 'FAIL'), path, 'scrollWidth', sw, 'inner', iw, 'nav', nav)
        if audit:
            r = page.evaluate(AUDIT_JS)
            for w in r['wide'][:6]: print('    wide:', w)
            print('    small targets:', len(r['small']), '| inputs <16px:', r['tiny'])
            for s in r['small'][:12]: print('     ', s)
    b.close()
sys.exit(1 if bad else 0)
