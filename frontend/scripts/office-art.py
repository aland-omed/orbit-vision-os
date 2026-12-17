"""Authoring script for the Living Office v0 SVG art (docs/UI-UX.md, office art rules).

The SVG files in frontend/src/office/art/ are the art; this script is how their geometry was
computed (2:1 isometric, tile 96 x 48 px), so a change to a piece can be regenerated instead of
hand-editing polygon coordinates. Run: python3 frontend/scripts/office-art.py frontend/src/office/art

Rules followed: flat geometric, two-tone shading (top light, left mid, right dark), no outline
heavier than 1 px, soft ambient occlusion under furniture, department colors as {{hue}} tokens.
Text is never drawn in the art: names and statuses are DOM overlays.
"""

import os
import sys

OUT = sys.argv[1]
TW, TH = 96, 48


def P(gx, gy, z=0.0):
    return ((gx - gy) * TW / 2, (gx + gy) * TH / 2 - z)


def pts(*ps):
    return " ".join(f"{x:.1f},{y:.1f}" for x, y in ps)


def box(x0, x1, y0, y1, h, top, left, right, z0=0.0, stroke=True):
    s = 'stroke="rgba(255,255,255,0.07)" stroke-width="1" stroke-linejoin="round"' if stroke else ""
    t = pts(P(x0, y0, z0 + h), P(x1, y0, z0 + h), P(x1, y1, z0 + h), P(x0, y1, z0 + h))
    l = pts(P(x0, y1, z0 + h), P(x1, y1, z0 + h), P(x1, y1, z0), P(x0, y1, z0))
    r = pts(P(x1, y0, z0 + h), P(x1, y1, z0 + h), P(x1, y1, z0), P(x1, y0, z0))
    return (
        f'<polygon points="{l}" fill="{left}" {s}/>'
        f'<polygon points="{r}" fill="{right}" {s}/>'
        f'<polygon points="{t}" fill="{top}" {s}/>'
    )


def ao(rx, ry, cy=0.0, op=0.45):
    return f'<ellipse cx="0" cy="{cy:.1f}" rx="{rx:.1f}" ry="{ry:.1f}" fill="url(#ao)" opacity="{op}"/>'


DEFS = (
    '<defs><radialGradient id="ao"><stop offset="0" stop-color="#000" stop-opacity="0.9"/>'
    '<stop offset="0.6" stop-color="#000" stop-opacity="0.45"/>'
    '<stop offset="1" stop-color="#000" stop-opacity="0"/></radialGradient></defs>'
)


def svg(name, vb, body, comment):
    x, y, w, h = vb
    doc = (
        f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="{x} {y} {w} {h}" width="{w}" height="{h}">\n'
        f"<!-- {comment} Anchor (0,0) is the floor point under the piece. Double-brace tokens are filled at load. -->\n"
        f"{DEFS}{body}\n</svg>\n"
    )
    with open(os.path.join(OUT, name), "w") as f:
        f.write(doc)


TOP, LEFT, RIGHT = "#2B3340", "#212833", "#191F28"
BG2 = "#1A2029"


def _rgb(c):
    n = int(c[1:], 16)
    return (n >> 16) & 255, (n >> 8) & 255, n & 255


def mix(a, b, t):
    """Linear mix of two hex colors; t = share of b (same as art/index.ts mix)."""
    ca, cb = _rgb(a), _rgb(b)
    return "#" + "".join(f"{round(x + (y - x) * t):02x}" for x, y in zip(ca, cb))


def muted(hue):
    """Department accent on furniture and floor: about 45 percent hue over --bg-2 (docs/UI-UX.md).
    Full --accent stays reserved for working rings, lit screens and tool chips."""
    return mix(hue, BG2, 0.55)


def screen_face(gx, gy0, gy1, z, h):
    return pts(
        P(gx, gy0 + 0.03, z + 7), P(gx, gy1 - 0.03, z + 7), P(gx, gy1 - 0.03, z + h + 1), P(gx, gy0 + 0.03, z + h + 1)
    )


def monitor(gx, gy0, gy1, z, h=22):
    """Thin monitor with its screen on the +gx face, which faces the viewer."""
    stand = box(gx - 0.05, gx - 0.01, -0.03, 0.03, 4, "#2F3845", "#262E39", "#1E252F", z0=z, stroke=False)
    body = box(gx - 0.06, gx, gy0, gy1, h, "#2F3845", "#262E39", "#1B212A", z0=z + 4)
    return stand + body + f'<polygon points="{screen_face(gx, gy0, gy1, z, h)}" fill="#0E1319"/>'


def monitor_lit(gx, gy0, gy1, z, h=22):
    """Lit screen and a soft spill on the desk; drawn only while the seated role has a running step."""
    sx, sy = P(gx, (gy0 + gy1) / 2, z + 2)
    lines = ""
    for i in range(3):
        a = P(gx, gy0 + 0.08, z + h - 4 - i * 4)
        b = P(gx, gy0 + 0.26 - i * 0.03, z + h - 4 - i * 4)
        lines += (
            f'<line x1="{a[0]:.1f}" y1="{a[1]:.1f}" x2="{b[0]:.1f}" y2="{b[1]:.1f}" '
            'stroke="#0B0E13" stroke-opacity="0.55" stroke-width="1"/>'
        )
    return (
        f'<ellipse cx="{sx + 10:.1f}" cy="{sy + 4:.1f}" rx="26" ry="9" fill="#3DD6D0" opacity="0.16"/>'
        f'<polygon points="{screen_face(gx, gy0, gy1, z, h)}" fill="#3DD6D0"/>{lines}'
    )


def front_strip(x0, x1, y1, h):
    return f'<polygon points="{pts(P(x0, y1, h), P(x1, y1, h), P(x1, y1, h - 3), P(x0, y1, h - 3))}" fill="{{{{hue}}}}"/>'


# Work desk: 1.0 x 0.55 tiles, 26 px high.
W, D, H = 1.0, 0.55, 26
x0, x1, y0, y1 = -W / 2, W / 2, -D / 2, D / 2
desk = ao(58, 22, 2) + box(x0, x1, y0, y1, H, TOP, LEFT, RIGHT) + front_strip(x0, x1, y1, H)
desk += box(0.05, 0.3, -0.05, 0.12, 1.5, "#3A4452", "#2E3642", "#262D37", z0=H, stroke=False)
desk += monitor(-0.12, -0.2, 0.2, H)
VB_DESK = (-64, -66, 128, 96)
svg("desk.svg", VB_DESK, desk, "Work desk, 1 x 0.55 tiles, monitor screen facing the viewer.")
svg("desk-screen-lit.svg", VB_DESK, monitor_lit(-0.12, -0.2, 0.2, H), "Lit screen overlay for desk.svg.")

# Director's desk: 1.4 x 0.7 tiles, two monitors and a plant.
W, D, H = 1.4, 0.7, 28
x0, x1, y0, y1 = -W / 2, W / 2, -D / 2, D / 2
dd = ao(80, 30, 2) + box(x0, x1, y0, y1, H, "#2E3644", LEFT, RIGHT) + front_strip(x0, x1, y1, H)
dd += box(0.45, 0.62, 0.1, 0.3, 10, "#3C4656", "#2F3845", "#262D38", z0=H, stroke=False)
px, py = P(0.53, 0.2, H + 18)
dd += f'<ellipse cx="{px:.1f}" cy="{py:.1f}" rx="9" ry="8" fill="#6B7A70"/>'
dd += f'<ellipse cx="{px + 3:.1f}" cy="{py + 1:.1f}" rx="6" ry="6" fill="#56645B"/>'
dd += monitor(-0.3, -0.28, 0.12, H) + monitor(0.05, -0.3, 0.05, H, h=18)
VB_DD = (-84, -78, 168, 120)
svg("director-desk.svg", VB_DD, dd, "Director's desk, 1.4 x 0.7 tiles.")
svg(
    "director-desk-screen-lit.svg",
    VB_DD,
    monitor_lit(-0.3, -0.28, 0.12, H) + monitor_lit(0.05, -0.3, 0.05, H, h=18),
    "Lit screens for director-desk.svg.",
)

# Owner's desk: 1.6 x 0.8 tiles with an approvals tray.
W, D, H = 1.6, 0.8, 28
x0, x1, y0, y1 = -W / 2, W / 2, -D / 2, D / 2
od = ao(92, 34, 2) + box(x0, x1, y0, y1, H, "#303845", LEFT, RIGHT) + front_strip(x0, x1, y1, H)
od += box(0.15, 0.55, -0.2, 0.15, 5, "#3A414D", "#2E343E", "#252A33", z0=H)
od += box(0.2, 0.5, -0.15, 0.1, 2, "#E9E3D6", "#CFC8BA", "#B9B2A4", z0=H + 4, stroke=False)
od += monitor(-0.4, -0.3, 0.1, H)
# Lit overlay for the owner's desk: drawn only while an approval is pending (approval.requested not yet decided).
# Amber is the approval color (docs/UI-UX.md): a warm pool of light on the tray and a lit tray edge.
tx, ty = P(0.35, -0.02, H + 3)
od_lit = (
    f'<ellipse cx="{tx:.1f}" cy="{ty + 4:.1f}" rx="40" ry="15" fill="#F5A524" opacity="0.18"/>'
    f'<polygon points="{pts(P(0.15, -0.2, H + 5), P(0.55, -0.2, H + 5), P(0.55, 0.15, H + 5), P(0.15, 0.15, H + 5))}" fill="#F5A524" fill-opacity="0.35"/>'
    f'<polygon points="{pts(P(0.2, -0.15, H + 6), P(0.5, -0.15, H + 6), P(0.5, 0.1, H + 6), P(0.2, 0.1, H + 6))}" fill="#E9E3D6"/>'
)
svg("owner-desk-lit.svg", (-100, -76, 200, 124), od_lit, "Lit tray and warm light on the owner's desk while an approval is pending.")
svg("owner-desk.svg", (-100, -76, 200, 124), od,"Owner's desk, 1.6 x 0.8 tiles; the owner is the human user and has no figure.")

# The owner's chair, empty.
ch = ao(22, 9, 1) + box(-0.14, 0.14, -0.14, 0.14, 14, "#3A3F4C", "#2C313C", "#232731")
ch += box(-0.16, 0.14, -0.2, -0.12, 26, "#3F4553", "#30353F", "#262A33", z0=14)
svg("chair.svg", (-26, -48, 52, 58), ch, "The owner's chair, empty.")

# Review table: low oval table with papers.
rt = ao(86, 34, 4)
rt += '<path d="M -78 -20 A 78 34 0 0 0 78 -20 L 78 -12 A 78 34 0 0 1 -78 -12 Z" fill="#1E242E"/>'
rt += '<ellipse cx="0" cy="-20" rx="78" ry="34" fill="#2E3542" stroke="rgba(255,255,255,0.07)"/>'
rt += '<ellipse cx="0" cy="-20" rx="70" ry="29" fill="none" stroke="{{hue}}" stroke-opacity="0.55" stroke-width="1"/>'
for gx, gy in [(-0.3, 0.05), (0.25, -0.1), (0.0, 0.25)]:
    corners = [P(gx - 0.12, gy - 0.08, 21), P(gx + 0.12, gy - 0.08, 21), P(gx + 0.12, gy + 0.08, 21), P(gx - 0.12, gy + 0.08, 21)]
    rt += f'<polygon points="{pts(*corners)}" fill="#E9E3D6" opacity="0.85"/>'
svg("review-table.svg", (-92, -60, 184, 100), rt, "Review table in the Creative zone.")

# Handoff dossier: neutral paper; a 2 px stripe in the sender's department hue ({{hue}}).
PAPER, PAPER_D = "#E8E2D4", "#CFC8B8"
dz = (
    '<ellipse cx="0" cy="3" rx="16" ry="5" fill="url(#ao)" opacity="0.5"/>'
    f'<path d="M -15 -22 L -4 -22 L -1 -19 L 15 -19 L 15 0 L -15 0 Z" fill="{PAPER_D}"/>'
    f'<path d="M -15 -16 L 15 -16 L 15 0 L -15 0 Z" fill="{PAPER}"/>'
    '<rect x="-11" y="-12" width="14" height="2" rx="1" fill="#0B0E13" opacity="0.35"/>'
    '<rect x="-11" y="-7" width="20" height="2" rx="1" fill="#0B0E13" opacity="0.22"/>'
    '<rect x="-15" y="-16" width="2" height="16" fill="{{hue}}"/>'
)
svg("dossier.svg", (-18, -26, 36, 32), dz, "Handoff dossier, neutral paper with the sender's hue stripe; slides between desks for 400 ms on handoff.created.")


# Identity props: one per role, drawn on its desk top. Anchor (0,0) is the desk-top point.
# Neutral materials; no department accent, so a prop never reads as a status.
INK, INK_L, INK_D, METAL = "#3B4350", "#4A5361", "#2C323C", "#8A93A0"


def prop(name, body, comment, vb=(-16, -24, 32, 30)):
    svg(f"prop-{name}.svg", vb, '<ellipse cx="0" cy="1" rx="11" ry="4" fill="url(#ao)" opacity="0.35"/>' + body, comment)


def slab(x0, x1, y0, y1, h, top, z0=0.0):
    return box(x0, x1, y0, y1, h, top, mix(top, "#0B0E13", 0.25), mix(top, "#0B0E13", 0.45), z0=z0, stroke=False)


prop("headset", (
    '<path d="M -8 -4 C -8 -16 8 -16 8 -4" fill="none" stroke="#9AA3AF" stroke-width="2"/>'
    f'<rect x="-10" y="-7" width="5" height="7" rx="2" fill="{INK_L}"/>'
    f'<rect x="5" y="-7" width="5" height="7" rx="2" fill="{INK_L}"/>'
    '<path d="M -7 -1 Q -2 3 3 1" fill="none" stroke="#9AA3AF" stroke-width="1"/>'
), "Director: headset.")
prop("sources", slab(-0.14, 0.14, -0.1, 0.1, 3, "#D9D2C2") + slab(-0.12, 0.12, -0.09, 0.09, 3, "#6E7C8C", z0=3) + slab(-0.13, 0.11, -0.1, 0.08, 3, "#C9C1AF", z0=6) + slab(-0.1, 0.12, -0.08, 0.08, 3, "#8C7D6A", z0=9), "Researcher: a stack of sources.")
prop("roadmap", slab(-0.02, 0.02, -0.16, 0.16, 16, INK_L) + '<rect x="-7" y="-15" width="10" height="2" rx="1" fill="#C9C1AF"/><rect x="-4" y="-11" width="10" height="2" rx="1" fill="#C9C1AF" opacity="0.8"/><rect x="-1" y="-7" width="7" height="2" rx="1" fill="#C9C1AF" opacity="0.6"/>', "Strategist: a standing roadmap card.")
prop("phone", slab(-0.07, 0.07, -0.12, 0.12, 2, "#2A3038") + '<rect x="-3" y="-4" width="6" height="1" rx="0.5" fill="#6B7480"/>', "Account Lead: a phone.")
prop("chart", slab(-0.12, -0.06, -0.04, 0.04, 6, "#6E7C8C") + slab(-0.03, 0.03, -0.04, 0.04, 11, "#8995A3") + slab(0.06, 0.12, -0.04, 0.04, 16, "#A4AEBA"), "Ads and Analytics: a small bar chart.")
prop("swatches", (
    '<g transform="translate(0,-3)">'
    '<rect x="-2" y="-14" width="4" height="14" rx="1.5" fill="#B7A28C" transform="rotate(-35)"/>'
    '<rect x="-2" y="-14" width="4" height="14" rx="1.5" fill="#8F9EAE" transform="rotate(-12)"/>'
    '<rect x="-2" y="-14" width="4" height="14" rx="1.5" fill="#A88F9A" transform="rotate(12)"/>'
    '<rect x="-2" y="-14" width="4" height="14" rx="1.5" fill="#9AA58E" transform="rotate(35)"/>'
    f'<circle cx="0" cy="0" r="1.6" fill="{METAL}"/></g>'
), "Creative Director: a fan of colour swatches.")
prop("notebook", slab(-0.14, 0.14, -0.1, 0.1, 3, "#E2DBCB") + slab(-0.14, -0.11, -0.1, 0.1, 3.5, "#5D6672"), "Writer: a notebook.")
prop("globe", (
    f'<rect x="-4" y="-2" width="8" height="2" rx="1" fill="{INK_D}"/>'
    f'<rect x="-0.75" y="-6" width="1.5" height="5" fill="{METAL}"/>'
    '<circle cx="0" cy="-12" r="6.5" fill="#6F8796"/>'
    '<path d="M 0 -18.5 C -4 -15 -4 -9 0 -5.5 M 0 -18.5 C 4 -15 4 -9 0 -5.5 M -6.5 -12 L 6.5 -12" fill="none" stroke="#C9D2D8" stroke-opacity="0.7" stroke-width="0.8"/>'
), "Localizer: a globe.")
prop("tablet", slab(-0.15, 0.15, -0.11, 0.11, 2, "#262C35") + slab(-0.12, 0.12, -0.08, 0.08, 0.5, "#4B5563", z0=2) + '<path d="M 8 -3 L 15 -9" stroke="#C9C1AF" stroke-width="1.6" stroke-linecap="round"/>', "Graphic Designer: a tablet and stylus.")
prop("layouts", slab(-0.13, 0.13, -0.1, 0.1, 2, "#C9C1AF") + slab(-0.11, 0.15, -0.12, 0.08, 2, "#DDD6C6", z0=2) + '<path d="M -4 -6 L 4 -2 M -1 -8 L 7 -4" stroke="#7D8794" stroke-width="0.8"/>', "Template Studio: a stack of layout cards.")
prop("clipboard", slab(-0.12, 0.12, -0.15, 0.15, 2, "#7A6B58") + slab(-0.1, 0.1, -0.12, 0.13, 0.5, "#E2DBCB", z0=2) + slab(-0.04, 0.04, -0.15, -0.1, 2, METAL, z0=2), "Quality Reviewer: a clipboard.")
prop("clapper", slab(-0.14, 0.14, -0.1, 0.1, 9, "#2A3038") + '<path d="M -10 -14 L 3 -20 L 6 -17 L -7 -11 Z" fill="#D9D2C2"/><path d="M -7 -15.5 L -4 -17 M -2 -18 L 1 -19.5" stroke="#2A3038" stroke-width="1.6"/>', "Producer: a clapperboard.")

# Characters, 48 px tall at 1x, feet at the anchor. {{body}} / {{bodyDeep}} are filled per role;
# {{skin}} / {{skinD}} per person and {{hair}} is hair markup (art/index.ts HAIR_STYLES) drawn around a
# head centred on (0, 0), so every figure reads as an individual (docs/UI-UX.md: eleven roles plus
# Template Studio plus two humans).
LEG_L, LEG_R = "#2B303B", "#242833"


def person(arms, head_dy=0.0, legs=None, extra=""):
    s = '<ellipse cx="0" cy="0" rx="13" ry="5" fill="url(#ao)" opacity="0.55"/>'
    s += legs or (
        f'<rect x="-7" y="-18" width="6" height="18" rx="2" fill="{LEG_L}"/>'
        f'<rect x="1" y="-18" width="6" height="18" rx="2" fill="{LEG_R}"/>'
    )
    s += '<rect x="-10" y="-35" width="20" height="21" rx="6" fill="{{body}}"/>'
    s += '<path d="M 0 -35 L 4 -35 A 6 6 0 0 1 10 -29 L 10 -20 A 6 6 0 0 1 4 -14 L 0 -14 Z" fill="{{bodyDeep}}"/>'
    s += '<rect x="-6" y="-29" width="5" height="2" rx="1" fill="#F2F4F7" opacity="0.7"/>'
    s += arms
    hy = -41 + head_dy
    s += f'<g transform="translate(0,{hy})"><circle cx="0" cy="0" r="7" fill="{{{{skin}}}}"/>'
    s += '<path d="M 0 -7 A 7 7 0 0 1 0 7 Z" fill="{{skinD}}"/>{{hair}}</g>'
    return s + extra


idle_arms = (
    '<rect x="-13.5" y="-33" width="4" height="15" rx="2" fill="{{bodyDeep}}"/>'
    '<rect x="9.5" y="-33" width="4" height="15" rx="2" fill="{{bodyDeep}}"/>'
)
work_arms = (
    '<path d="M -12 -32 L -8 -32 L -2 -19 L -6 -17 Z" fill="{{bodyDeep}}"/>'
    '<path d="M 12 -32 L 8 -32 L 4 -19 L 8 -17 Z" fill="{{bodyDeep}}"/>'
    '<circle cx="-4" cy="-17.5" r="2.2" fill="{{skin}}"/><circle cx="6" cy="-17.5" r="2.2" fill="{{skin}}"/>'
)
blocked_arms = (
    '<rect x="-13.5" y="-33" width="4" height="15" rx="2" fill="{{bodyDeep}}"/>'
    '<path d="M 9 -33 L 13 -34 L 15 -50 L 11 -50 Z" fill="{{bodyDeep}}"/>'
    '<circle cx="13" cy="-52" r="2.6" fill="{{skin}}"/>'
)
# Reviewing: a clipboard held up in front of the chest and a magnifier in the raised hand.
review_arms = (
    '<path d="M -12 -32 L -8 -32 L -3 -26 L -7 -23 Z" fill="{{bodyDeep}}"/>'
    '<path d="M 12 -32 L 8 -32 L 5 -42 L 9 -43 Z" fill="{{bodyDeep}}"/>'
    '<rect x="-9" y="-30" width="11" height="13" rx="1.5" fill="#7A6B58"/>'
    '<rect x="-7.5" y="-28.5" width="8" height="10" rx="1" fill="#E2DBCB"/>'
    '<path d="M -6 -26 H -0.5 M -6 -23.5 H -1.5 M -6 -21 H -0.5" stroke="#0B0E13" stroke-opacity="0.4" stroke-width="1"/>'
    '<circle cx="10" cy="-47" r="4.5" fill="none" stroke="#C9D2D8" stroke-width="1.6"/>'
    '<circle cx="10" cy="-47" r="3" fill="#C9D2D8" fill-opacity="0.18"/>'
    '<path d="M 7 -43.5 L 6 -42" stroke="#C9D2D8" stroke-width="2" stroke-linecap="round"/>'
    '<circle cx="6.5" cy="-41.5" r="2" fill="{{skin}}"/>'
)
# Celebrating: both arms up and a few sparkles.
celebrate_arms = (
    '<path d="M -10 -33 L -6 -33 L -13 -52 L -17 -50 Z" fill="{{bodyDeep}}"/>'
    '<path d="M 10 -33 L 6 -33 L 13 -52 L 17 -50 Z" fill="{{bodyDeep}}"/>'
    '<circle cx="-15" cy="-53" r="2.6" fill="{{skin}}"/><circle cx="15" cy="-53" r="2.6" fill="{{skin}}"/>'
)
sparkles = "".join(
    f'<path d="M {x} {y - 3} L {x + 1} {y - 1} L {x + 3} {y} L {x + 1} {y + 1} L {x} {y + 3} L {x - 1} {y + 1} L {x - 3} {y} L {x - 1} {y - 1} Z" fill="#F2F4F7" fill-opacity="0.85"/>'
    for x, y in [(-14, -64), (0, -70), (14, -63)]
)
walk_arms_a = (
    '<rect x="-13" y="-33" width="4" height="15" rx="2" fill="{{bodyDeep}}" transform="rotate(14 -11 -33)"/>'
    '<rect x="9" y="-33" width="4" height="15" rx="2" fill="{{bodyDeep}}" transform="rotate(-14 11 -33)"/>'
)
walk_arms_b = (
    '<rect x="-13" y="-33" width="4" height="15" rx="2" fill="{{bodyDeep}}" transform="rotate(-14 -11 -33)"/>'
    '<rect x="9" y="-33" width="4" height="15" rx="2" fill="{{bodyDeep}}" transform="rotate(14 11 -33)"/>'
)
walk_legs_a = (
    f'<rect x="-9" y="-18" width="6" height="18" rx="2" fill="{LEG_L}" transform="rotate(10 -6 -18)"/>'
    f'<rect x="3" y="-18" width="6" height="16" rx="2" fill="{LEG_R}" transform="rotate(-12 6 -18)"/>'
)
walk_legs_b = (
    f'<rect x="-9" y="-18" width="6" height="16" rx="2" fill="{LEG_L}" transform="rotate(-12 -6 -18)"/>'
    f'<rect x="3" y="-18" width="6" height="18" rx="2" fill="{LEG_R}" transform="rotate(10 6 -18)"/>'
)
VB_CH = (-22, -76, 44, 82)
svg("character-idle.svg", VB_CH, person(idle_arms), "Character, idle: upright, arms down, desaturated body. Static, no loop.")
svg("character-working.svg", VB_CH, person(work_arms, head_dy=1.5), "Character, working: leaning in, hands on the desk.")
svg("character-blocked.svg", VB_CH, person(blocked_arms), "Character, blocked: hand raised for help.")
svg("character-reviewing.svg", VB_CH, person(review_arms), "Character, reviewing: clipboard in front, magnifier raised. Only at the review table, on review.requested.")
svg("character-walking-a.svg", VB_CH, person(walk_arms_a, legs=walk_legs_a), "Character, walking, frame A. Only while a recorded event moves the role along the path graph.")
svg("character-walking-b.svg", VB_CH, person(walk_arms_b, legs=walk_legs_b), "Character, walking, frame B.")
svg("character-celebrating.svg", VB_CH, person(celebrate_arms, extra=sparkles), "Character, celebrating complete: arms up, sparkles. Plays once after run.completed approved.")

# Ground plate under the two human avatars: a pale dashed ring, so a person is never mistaken for an agent role.
svg(
    "human-plate.svg",
    (-22, -10, 44, 20),
    '<ellipse cx="0" cy="0" rx="18" ry="7" fill="#F2F4F7" fill-opacity="0.10"/>'
    '<ellipse cx="0" cy="0" rx="18" ry="7" fill="none" stroke="#F2F4F7" stroke-opacity="0.55" stroke-width="1" stroke-dasharray="3 2"/>',
    "Human marker: a dashed pale ring under the videographer and the editor.",
)

# Production corner furniture for the humans: camera cart and edit bay.
cc = ao(40, 15, 2)
cc += box(-0.34, 0.34, -0.2, 0.2, 3, "#2A3038", "#20252D", "#181C23", z0=10)
for gx, gy in [(-0.3, -0.16), (0.26, -0.16), (-0.3, 0.12), (0.26, 0.12)]:
    cc += box(gx, gx + 0.04, gy, gy + 0.04, 10, "#3A4452", "#2E3642", "#262D37", stroke=False)
cc += box(-0.12, 0.14, -0.1, 0.1, 9, "#3B4350", "#2C323C", "#232830", z0=13)
cc += box(0.14, 0.3, -0.06, 0.06, 6, "#1A1F27", "#14181E", "#0E1115", z0=14.5)
lx, ly = P(0.3, 0, 17.5)
cc += f'<ellipse cx="{lx:.1f}" cy="{ly:.1f}" rx="2.4" ry="3.2" fill="#6EC1FF" fill-opacity="0.35"/>'
cc += front_strip(-0.34, 0.34, 0.2, 13)
svg("camera-cart.svg", (-44, -60, 88, 76), cc, "Camera cart for the videographer: a wheeled shelf, camera body and lens.")

W, D, H = 1.3, 0.6, 26
x0, x1, y0, y1 = -W / 2, W / 2, -D / 2, D / 2
eb = ao(74, 28, 2) + box(x0, x1, y0, y1, H, TOP, LEFT, RIGHT) + front_strip(x0, x1, y1, H)
eb += box(0.1, 0.4, -0.12, 0.1, 1.5, "#3A4452", "#2E3642", "#262D37", z0=H, stroke=False)
eb += monitor(-0.14, -0.3, -0.02, H, h=20) + monitor(-0.14, 0.04, 0.32, H, h=20)
svg("edit-bay.svg", (-76, -72, 152, 104), eb, "Edit bay for the video editor: two monitors and a keyboard on a 1.3 tile desk.")

# Artifact thumbnails on the desk monitor (same box as desk.svg). Neutral paper tones: the lit cyan
# screen stays the only "working" signal. Drawn only for an artifact an event recorded.
H_DESK = 26


def face_pt(a, z):
    return P(-0.12, a, z)


def thumb(name, inner, comment):
    zb, zt = H_DESK + 11, H_DESK + 20
    back = pts(face_pt(-0.15, zb), face_pt(0.15, zb), face_pt(0.15, zt), face_pt(-0.15, zt))
    svg(f"thumb-{name}.svg", VB_DESK, f'<polygon points="{back}" fill="#E8E2D4"/>{inner(zb, zt)}', comment)


def line(a0, a1, z, op=0.45):
    p, q = face_pt(a0, z), face_pt(a1, z)
    return f'<line x1="{p[0]:.1f}" y1="{p[1]:.1f}" x2="{q[0]:.1f}" y2="{q[1]:.1f}" stroke="#0B0E13" stroke-opacity="{op}" stroke-width="1.2" stroke-linecap="round"/>'


def poly(ps, fill, op=0.7):
    return f'<polygon points="{pts(*ps)}" fill="{fill}" fill-opacity="{op}"/>'


thumb("text", lambda zb, zt: line(-0.11, 0.1, zt - 2.5) + line(-0.11, 0.06, zt - 5) + line(-0.11, 0.09, zt - 7.5), "Thumbnail: a text artifact.")
thumb(
    "image",
    lambda zb, zt: poly([face_pt(-0.13, zb + 1), face_pt(-0.04, zt - 3), face_pt(0.02, zb + 4), face_pt(0.07, zt - 5), face_pt(0.13, zb + 1)], "#6E7C8C", 0.8)
    + f'<circle cx="{face_pt(0.08, zt - 2)[0]:.1f}" cy="{face_pt(0.08, zt - 2)[1]:.1f}" r="1.6" fill="#B7A28C"/>',
    "Thumbnail: an image or graphic artifact.",
)
thumb(
    "layout",
    lambda zb, zt: poly([face_pt(-0.13, zt - 1), face_pt(0.0, zt - 1), face_pt(0.0, zt - 5), face_pt(-0.13, zt - 5)], "#8F9EAE", 0.85)
    + poly([face_pt(0.02, zt - 1), face_pt(0.13, zt - 1), face_pt(0.13, zb + 4), face_pt(0.02, zb + 4)], "#B7A28C", 0.85)
    + poly([face_pt(-0.13, zt - 6.5), face_pt(0.0, zt - 6.5), face_pt(0.0, zb + 1), face_pt(-0.13, zb + 1)], "#A88F9A", 0.85),
    "Thumbnail: a layout, template or carousel artifact.",
)
thumb(
    "video",
    lambda zb, zt: poly([face_pt(-0.04, zt - 2), face_pt(0.07, (zb + zt) / 2), face_pt(-0.04, zb + 2)], "#2A3038", 0.8),
    "Thumbnail: a video or shot-plan artifact.",
)
thumb("other", lambda zb, zt: line(-0.08, 0.08, (zb + zt) / 2, 0.55), "Thumbnail: any other artifact kind.")

# Floor: 10 x 10 tiles, cropped stage (984 x 568) around the floor and its low back walls.
STAGE_W, STAGE_H = 984, 568
OX, OY = 492, 64
WALL = 44


def F(gx, gy, z=0.0):
    x, y = P(gx, gy, z)
    return (x + OX, y + OY)


def zone(gx0, gx1, gy0, gy1, fill, op, stroke=None, stroke_op=0.6):
    fill_attr = f'fill="{fill}" fill-opacity="{op}"' if fill else 'fill="none"'
    s = f' stroke="{stroke}" stroke-opacity="{stroke_op}" stroke-width="1"' if stroke else ""
    return f'<polygon points="{pts(F(gx0, gy0), F(gx1, gy0), F(gx1, gy1), F(gx0, gy1))}" {fill_attr}{s}/>'


def wall_seg(a0, a1, along, face, glazed=False):
    """A wall segment on a top edge: along 'gx' (gy = 0) or 'gy' (gx = 0), from a0 to a1."""
    pt = (lambda a, z=0.0: F(a, 0, z)) if along == "gx" else (lambda a, z=0.0: F(0, a, z))
    quad = pts(pt(a0), pt(a1), pt(a1, WALL), pt(a0, WALL))
    if not glazed:
        cap = pts(pt(a0, WALL), pt(a1, WALL), pt(a1, WALL + 3), pt(a0, WALL + 3))
        return f'<polygon points="{quad}" fill="{face}"/><polygon points="{cap}" fill="#2A313C"/>'
    # Glass: a light translucent pane with mullions every half tile and a sill.
    s = f'<polygon points="{quad}" fill="#9FB4C8" fill-opacity="0.07" stroke="#C9D6E2" stroke-opacity="0.22" stroke-width="1"/>'
    n = int(round((a1 - a0) * 2))
    for i in range(1, n):
        a = a0 + (a1 - a0) * i / n
        b, t = pt(a), pt(a, WALL)
        s += f'<line x1="{b[0]:.1f}" y1="{b[1]:.1f}" x2="{t[0]:.1f}" y2="{t[1]:.1f}" stroke="#C9D6E2" stroke-opacity="0.18" stroke-width="1"/>'
    sill = pts(pt(a0), pt(a1), pt(a1, 4), pt(a0, 4))
    s += f'<polygon points="{sill}" fill="#2A313C"/>'
    return s


fl = ""
# Back walls first (behind everything): top-left edge (gx = 0) lit, top-right edge (gy = 0) in shade.
# The Director's office (gx, gy < 4.6) is glazed.
fl += wall_seg(4.6, 10, "gy", "#1D232C") + wall_seg(0, 4.6, "gy", None, glazed=True)
fl += wall_seg(4.6, 10, "gx", "#161B22") + wall_seg(0, 4.6, "gx", None, glazed=True)
a, b = F(0, 10), F(10, 10)
fl += f'<polygon points="{pts(a, b, (b[0], b[1] + 14), (a[0], a[1] + 14))}" fill="#0E1218"/>'
a, b = F(10, 0), F(10, 10)
fl += f'<polygon points="{pts(a, b, (b[0], b[1] + 14), (a[0], a[1] + 14))}" fill="#0A0D12"/>'
fl += zone(0, 10, 0, 10, "#141922", 1, "#FFFFFF", 0.35)
for i in range(1, 10):
    for a, b in [(F(i, 0), F(i, 10)), (F(0, i), F(10, i))]:
        fl += f'<line x1="{a[0]:.1f}" y1="{a[1]:.1f}" x2="{b[0]:.1f}" y2="{b[1]:.1f}" stroke="#FFFFFF" stroke-opacity="0.035"/>'
fl += zone(0.2, 4.4, 0.2, 3.6, muted("#9B8CFF"), 0.18, muted("#9B8CFF"))
fl += zone(0.2, 4.6, 5.4, 9.8, muted("#3DD6D0"), 0.18, muted("#3DD6D0"))
fl += zone(5.2, 9.8, 0.2, 5.9, muted("#FF8FAB"), 0.18, muted("#FF8FAB"))
# The owner's zone is neutral: a --line-strong border and no tint (amber is for approvals).
fl += zone(6.4, 9.8, 6.4, 9.8, None, 0, "#FFFFFF", 0.14)
# Production corner (camera cart, edit bay): between the Strategy desks and the owner.
fl += zone(4.9, 6.3, 6.7, 9.8, muted("#F5A524"), 0.18, muted("#F5A524"))
corridor = [F(3.9, 3.6), F(4.2, 3.6), F(6.4, 5.8), F(6.4, 6.1), F(6.1, 6.4), F(5.8, 6.4), F(3.6, 4.2), F(3.6, 3.9)]
fl += f'<polygon points="{pts(*corridor)}" fill="#FFFFFF" fill-opacity="0.025"/>'
a, b = F(3.75, 3.75), F(6.25, 6.25)
fl += f'<line x1="{a[0]:.1f}" y1="{a[1]:.1f}" x2="{b[0]:.1f}" y2="{b[1]:.1f}" stroke="#FFFFFF" stroke-opacity="0.08" stroke-dasharray="4 8"/>'
with open(os.path.join(OUT, "floor.svg"), "w") as f:
    f.write(
        f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {STAGE_W} {STAGE_H}" width="{STAGE_W}" height="{STAGE_H}">\n'
        f"<!-- Office floor, 10 x 10 tiles of 96 x 48 px, origin ({OX}, {OY}), stage cropped to the floor and its walls. "
        "Zones: Management top (glazed), Research & Strategy left, Creative right, Production corner bottom-left of center, Owner bottom (neutral); corridor on the diagonal. -->\n"
        f"{DEFS}{fl}\n</svg>\n"
    )
print("ok")

# Owner-requested studio finishes and scenery extend the same coordinate system.
import runpy
runpy.run_path(os.path.join(os.path.dirname(__file__), "office-atmosphere-art.py"), run_name="__main__", init_globals={"ORBIT_ART_OUT": OUT})
