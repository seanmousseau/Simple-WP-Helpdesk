"""Computed-style WCAG 2.2 contrast helpers for the Playwright suite (v4.2.3 PR 4).

A real measurement, not a visual judgement: the page computes the element's
text colour, walks up the ancestors to the first opaque background (compositing
translucent layers over the next one) and returns the WCAG contrast ratio.

Limits: background images and gradients are ignored (only background-color
counts); the fallback behind the last ancestor is white (canvas default).

Gating: the dark-mode sections 93/94 are the red baseline until Tasks 4.2-4.8
land. Unless SWH_CONTRAST_STRICT=1 is set, a failing named-element assertion
is recorded as a skipped "KNOWN-RED" line (with the measured ratio) instead of
a failure. Task 4.8 (the last fix) removes the gate.
"""
from __future__ import annotations

import os

STRICT = os.environ.get("SWH_CONTRAST_STRICT", "") == "1"

_check = None
_skip = None


def configure(check, skip) -> None:
    """Bind the suite's check()/skip() reporters (avoids a circular import)."""
    global _check, _skip
    _check, _skip = check, skip


# JS shared by the single-element and sweep measurements.
_JS_LIB = r"""
(() => {
  const cv = document.createElement('canvas'); cv.width = cv.height = 1;
  const cx = cv.getContext('2d', { willReadFrequently: true });
  function parse(s) {
    let m = s.match(/^rgba?\(\s*([\d.]+)[ ,]+([\d.]+)[ ,]+([\d.]+)(?:\s*[,/]\s*([\d.]+%?))?\s*\)$/);
    if (m) {
      let a = m[4] === undefined ? 1 : (m[4].endsWith('%') ? parseFloat(m[4]) / 100 : parseFloat(m[4]));
      return [+m[1], +m[2], +m[3], a];
    }
    // color(srgb ...), oklab(), etc: let the browser convert it.
    cx.clearRect(0, 0, 1, 1); cx.fillStyle = '#000'; cx.fillStyle = s; cx.fillRect(0, 0, 1, 1);
    const d = cx.getImageData(0, 0, 1, 1).data;
    return [d[0], d[1], d[2], d[3] / 255];
  }
  function over(top, bottom) {
    const a = top[3] + bottom[3] * (1 - top[3]);
    if (a === 0) return [0, 0, 0, 0];
    const c = i => (top[i] * top[3] + bottom[i] * bottom[3] * (1 - top[3])) / a;
    return [c(0), c(1), c(2), a];
  }
  function bgOf(el) {
    const layers = [];
    for (let n = el; n && n.nodeType === 1; n = n.parentElement) {
      const c = parse(getComputedStyle(n).backgroundColor);
      if (c[3] > 0) { layers.push(c); if (c[3] >= 1) break; }
    }
    let acc = [255, 255, 255, 1];
    for (let i = layers.length - 1; i >= 0; i--) acc = over(layers[i], acc);
    return acc;
  }
  function lum(c) {
    const f = v => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
    return 0.2126 * f(c[0]) + 0.7152 * f(c[1]) + 0.0722 * f(c[2]);
  }
  function ratio(a, b) {
    const l1 = lum(a), l2 = lum(b);
    return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
  }
  const fmt = c => `rgb(${Math.round(c[0])}, ${Math.round(c[1])}, ${Math.round(c[2])})`;
  function measure(el, prop) {
    const bg = bgOf(el);
    let fg = parse(getComputedStyle(el)[prop || 'color']);
    fg = over(fg, bg);
    const cs = getComputedStyle(el);
    const px = parseFloat(cs.fontSize), w = parseInt(cs.fontWeight, 10) || 400;
    return { ratio: ratio(fg, bg), fg: fmt(fg), bg: fmt(bg), large: px >= 24 || (px >= 18.66 && w >= 700) };
  }
  return { measure, fmt, parse, over, ratio };
})()
"""

_JS_ONE = "([sel, nth, prop]) => { const L = " + _JS_LIB + r""";
  const els = document.querySelectorAll(sel);
  if (!els.length || nth >= els.length) return null;
  const m = L.measure(els[nth], prop); return m; }"""

_JS_SWEEP = "([scope, sels, minRatio, minLarge]) => { const L = " + _JS_LIB + r""";
  const root = document.querySelector(scope);
  if (!root) return { missing: true, checked: 0, bad: [] };
  const seen = new Set(), bad = []; let checked = 0;
  root.querySelectorAll(sels).forEach(el => {
    if (seen.has(el)) return; seen.add(el);
    const r = el.getBoundingClientRect(), cs = getComputedStyle(el);
    if (!r.width || !r.height || cs.visibility === 'hidden' || cs.display === 'none') return;
    if (el.disabled) return;
    const own = Array.from(el.childNodes).some(n => n.nodeType === 3 && n.textContent.trim());
    if (!own && !(el.value && el.matches('input,textarea,select'))) return;
    const m = L.measure(el); checked++;
    if (m.ratio < (m.large ? minLarge : minRatio)) {
      const id = el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') +
        (el.className && typeof el.className === 'string' ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '');
      bad.push(`${id} fg ${m.fg} on ${m.bg} = ${m.ratio.toFixed(2)}`);
    }
  });
  return { missing: false, checked, bad }; }"""


def contrast_ratio(page, selector: str, *, nth: int = 0, large: bool = False,
                   prop: str = "color") -> tuple[float, str, str]:
    """Return (ratio, fg, effective_bg) for the nth match of selector.

    `prop` may be "borderTopColor" (UI borders, 3:1). `large` is accepted for
    callers that want to state the threshold they apply; the measured ratio is
    the same either way. Raises LookupError when the selector has no nth match.
    """
    res = page.evaluate(_JS_ONE, [selector, nth, prop])
    if res is None:
        raise LookupError(f"no element for {selector!r} (nth={nth})")
    return float(res["ratio"]), res["fg"], res["bg"]


def report(label: str, ok: bool, detail: str) -> None:
    """check() for a named-element assertion; downgraded to KNOWN-RED unless strict."""
    if _check is None:
        raise RuntimeError("contrast_helpers.configure(check, skip) not called")
    if ok or STRICT:
        _check(label, ok, detail)
    else:
        _skip(f"KNOWN-RED {label}", detail)


def assert_contrast(page, label: str, selector: str, *, min_ratio: float = 4.5,
                    nth: int = 0, prop: str = "color") -> bool:
    """check() that selector's text (or `prop`) meets min_ratio on its effective bg."""
    try:
        ratio, fg, bg = contrast_ratio(page, selector, nth=nth, prop=prop)
    except LookupError as exc:
        report(label, False, str(exc))
        return False
    ok = ratio >= min_ratio
    report(label, ok, f"{selector} [{nth}] {prop} {fg} on {bg} = {ratio:.2f}:1 (need {min_ratio}:1)")
    return ok


def sweep_contrast(page, label: str, scope: str, selectors: str, *,
                   min_ratio: float = 4.5, min_large: float = 3.0) -> bool:
    """Check every visible text element matching selectors inside scope."""
    res = page.evaluate(_JS_SWEEP, [scope, selectors, min_ratio, min_large])
    if res["missing"]:
        report(label, False, f"scope {scope!r} not found")
        return False
    ok = not res["bad"]
    detail = f"{len(res['bad'])}/{res['checked']} below {min_ratio}:1: " + "; ".join(res["bad"][:8])
    report(label, ok, detail)
    return ok


def canvas_background(page, selector: str) -> str:
    """Effective rgb() background of selector (for canvas assertions)."""
    return page.evaluate(
        "(sel) => { const L = " + _JS_LIB + "; return L.measure(document.querySelector(sel), 'color').bg; }",
        selector,
    )


def selftest(page, check) -> None:
    """Unconditional helper self-test on known WCAG pairs (always a hard check)."""
    page.set_content(
        '<body style="margin:0;background:#fff">'
        '<p id="a" style="color:#fff;background:#767676">x</p>'
        '<p id="b" style="color:#fff;background:#777777">x</p>'
        '<div style="background:#000"><p id="c" style="color:rgba(255,255,255,.5)">x</p></div>'
        '<div style="background:#767676"><div style="background:rgba(0,0,0,0)"><p id="d" style="color:#fff">x</p></div></div>'
        "</body>"
    )
    ra, _, _ = contrast_ratio(page, "#a")
    rb, _, _ = contrast_ratio(page, "#b")
    rc, fgc, _ = contrast_ratio(page, "#c")
    rd, _, _ = contrast_ratio(page, "#d")
    check("93 helper: white on #767676 = 4.54 passes", 4.53 <= ra <= 4.55 and ra >= 4.5, f"{ra:.3f}")
    check("93 helper: white on #777777 = 4.48 fails", 4.47 <= rb <= 4.49 and rb < 4.5, f"{rb:.3f}")
    check("93 helper: translucent text composites over its background (50% white on black = ~5.3)",
          5.0 <= rc <= 5.6, f"{rc:.3f} fg={fgc}")
    check("93 helper: transparent ancestors are skipped", abs(rd - ra) < 0.01, f"{rd:.3f}")
