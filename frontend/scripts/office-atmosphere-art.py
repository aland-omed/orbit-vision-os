"""Deterministic SVG scenery; same 984x568 coordinates and existing seat anchors."""
from pathlib import Path
from math import sin
ROOT=Path(globals().get('ORBIT_ART_OUT', Path(__file__).resolve().parents[1]/'src/office/art'))
parts=[]
def add(s):parts.append(s)
def iso(x,y,z=0):return (492+(x-y)*48,64+(x+y)*24-z)
def pts(v):return ' '.join(f'{x:.1f},{y:.1f}' for x,y in v)
def poly(v,fill,stroke='none',width=.7,opacity=1):add(f'<polygon points="{pts(v)}" fill="{fill}" stroke="{stroke}" stroke-width="{width}" opacity="{opacity}" stroke-linejoin="round"/>')
def line(a,b,c,width=1,opacity=1):add(f'<path d="M{a[0]:.1f},{a[1]:.1f} L{b[0]:.1f},{b[1]:.1f}" fill="none" stroke="{c}" stroke-width="{width}" opacity="{opacity}" stroke-linecap="round"/>')
def rect(x,y,w,h,c,rx=0,opacity=1):add(f'<rect x="{x}" y="{y}" width="{w}" height="{h}" rx="{rx}" fill="{c}" opacity="{opacity}"/>')
def ellipse(x,y,rx,ry,c,opacity=1):add(f'<ellipse cx="{x:.1f}" cy="{y:.1f}" rx="{rx}" ry="{ry}" fill="{c}" opacity="{opacity}"/>')
def zone(x,y,w,h,c):poly([iso(x,y),iso(x+w,y),iso(x+w,y+h),iso(x,y+h)],c,'#d4e6e8',.6,.85)
def plant(gx,gy,scale=1):
 x,y=iso(gx,gy);ellipse(x,y+2,12*scale,5*scale,'#020b14',.4)
 poly([(x-7*scale,y-12*scale),(x+7*scale,y-12*scale),(x+5*scale,y),(x-5*scale,y)],'#697b81')
 ellipse(x,y-12*scale,7*scale,3*scale,'#9eb1ad');line((x,y-12*scale),(x,y-42*scale),'#4a7b72',2*scale)
 for dx,dy in [(-10,-30),(10,-36),(-8,-43),(7,-49),(0,-51)]:
  ellipse(x+dx*scale*.7,y+dy*scale,7*scale,4*scale,'#6a9b83' if dx<0 else '#8bb49a')
add('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 984 568" width="984" height="568">')
add('''<defs><linearGradient id="sky" x2="0" y2="1"><stop stop-color="#101a35"/><stop offset=".65" stop-color="#33405c"/><stop offset="1" stop-color="#bf8575"/></linearGradient><linearGradient id="wood" x2="1" y2="1"><stop stop-color="#3b3c46"/><stop offset="1" stop-color="#222b38"/></linearGradient><linearGradient id="glass" x2=".8" y2="1"><stop stop-color="#88bbc7" stop-opacity=".15"/><stop offset="1" stop-color="#6a8da9" stop-opacity=".035"/></linearGradient><radialGradient id="halo"><stop stop-color="#8adad7" stop-opacity=".12"/><stop offset="1" stop-color="#8adad7" stop-opacity="0"/></radialGradient><clipPath id="windows"><polygon points="12,249 492,9 972,249 972,304 492,64 12,304"/></clipPath></defs>''')
# Reflections and skyline live behind the glass, inside the wall footprint.
add('<g clip-path="url(#windows)">');rect(0,0,984,310,'url(#sky)')
for i in range(51):
 x=i*20;h=24+((i*37)%75);y=150+abs(492-x)*.22-h
 rect(x,y,16,h+125,'#152333' if i%2 else '#1d2f43')
 for j in range(4):
  for k in range(2):
   if (i+j+k)%3:rect(x+3+k*6,y+7+j*10,2,4,'#e7c799',opacity=.45)
add('</g>')
# Floating foundation, parquet and separate studio rugs.
poly([iso(0,10),iso(10,10),iso(10,10,-15),iso(0,10,-15)],'#111b29','#3c5162')
poly([iso(10,0),iso(10,10),iso(10,10,-15),iso(10,0,-15)],'#0f1723','#344354')
poly([iso(0,0),iso(10,0),iso(10,10),iso(0,10)],'url(#wood)','#657181')
for n in range(1,50):
 a=n/5;line(iso(0,a),iso(10,a),'#9e9286',.45,.1)
 for m in range(10):
  x=m+(n%3)/3;line(iso(x,a-.2),iso(x,a),'#b8a49b',.45,.12)
zone(.4,.4,4.05,3.1,'#302f49');zone(.35,4.6,3.95,4.35,'#203c42');zone(4.85,.4,4.75,4.1,'#463544');zone(5.0,7.4,4.5,2.3,'#473f34')
# Fine inset stitching around each rug.
for x,y,w,h in [(.55,.55,3.75,2.8),(.5,4.75,3.65,4.05),(5,.55,4.45,3.8),(5.15,7.55,4.2,2)]:
 poly([iso(x,y),iso(x+w,y),iso(x+w,y+h),iso(x,y+h)],'none','#c7bdb7',.5,.2)
# Continuous glazing and steel mullions.
for a,b in [((0,0),(10,0)),((0,0),(0,10))]:
 p,q=iso(*a),iso(*b);poly([p,q,(q[0],q[1]-55),(p[0],p[1]-55)],'url(#glass)','#8dabb9',.8)
 for j in range(11):
  gx=a[0]+(b[0]-a[0])*j/10;gy=a[1]+(b[1]-a[1])*j/10
  line(iso(gx,gy),iso(gx,gy,55),'#8396ac',1,.45)
 line(iso(*a,53),iso(*b,53),'#cfb8aa',1.5,.7)
# Director glass partition, opening onto the corridor.
for a,b in [((.45,3.65),(3.0,3.65)),((4.45,.45),(4.45,2.35))]:
 p,q=iso(*a),iso(*b);poly([p,q,(q[0],q[1]-42),(p[0],p[1]-42)],'url(#glass)','#8ea1ba',.7)
 line((p[0],p[1]-41),(q[0],q[1]-41),'#b8b0e3',1,.5)
# Wayfinding light strips, front edge, ceiling light pools.
for a,b in [((.12,9.95),(4.9,9.95)),((9.95,.15),(9.95,4.6)),((9.95,7.3),(9.95,9.95))]:
 line(iso(*a),iso(*b),'#79cec9',3,.12);line(iso(*a),iso(*b),'#9be0d6',.8,.75)
for x,y in [(2,2),(2.2,6.5),(7,2.5),(7,8.5)]:
 p=iso(x,y);ellipse(p[0],p[1],120,50,'url(#halo)')
# Decorative lounge in a free corridor pocket: oval rug, low couch, coffee table.
x,y=iso(5.2,5.6);ellipse(x,y+9,49,22,'#142d36',.9);ellipse(x,y+10,46,20,'none')
poly([iso(4.45,5.3,11),iso(5.35,5.3,11),iso(5.35,5.7,11),iso(4.45,5.7,11)],'#617881','#90a4aa')
poly([iso(4.45,5.7,11),iso(5.35,5.7,11),iso(5.35,5.7),iso(4.45,5.7)],'#405663')
line(iso(4.45,5.3,20),iso(5.35,5.3,20),'#7e939c',8)
for a in [4.6,4.95,5.3]:ellipse(*iso(a,5.51,13),7,4,'#849895')
x,y=iso(5.7,5.65);ellipse(x,y,17,9,'#13202c');line((x,y),(x,y-10),'#82939b',3);ellipse(x,y-10,18,9,'#b8a58f');ellipse(x+3,y-13,3,2,'#f0d4aa')
# Coffee console along the research wall and a pinboard of abstract paper, no fake metrics.
x,y=iso(.35,3.8);poly([(x-22,y-14),(x+17,y-32),(x+17,y-5),(x-22,y+14)],'#303f4a','#6a7f88');line((x-22,y-14),(x+17,y-32),'#c2ac8f',4)
rect(x-9,y-43,12,18,'#1b2933',2);rect(x-6,y-40,6,7,'#9eaea7',1);ellipse(x+9,y-25,3,2,'#e4d2b6')
for gx,gy,sc in [(.35,.5,.8),(.2,2.6,.9),(.2,6.9,.8),(.4,9.5,1.1),(4.1,.15,.8),(7.1,.2,1),(9.7,.45,1.1),(9.6,3.8,.8),(9.6,9.6,1),(4.7,6.5,.7)]:plant(gx,gy,sc)
# Books and a wall-mounted floating orbit mark.
x,y=iso(1.1,.02,28)
add(f'<g transform="translate({x:.1f},{y:.1f})"><ellipse rx="13" ry="6" fill="none" stroke="#b2e2dc" stroke-width="1.5" transform="rotate(-25)"/><circle r="4" fill="#b2e2dc"/><circle cx="12" cy="-5" r="2" fill="#eac69d"/></g>')
add('</svg>');(ROOT/'floor.svg').write_text('\n'.join(parts)+'\n')
# Furniture finishes share the original geometry and remain reproducible after the base generator.
import re
for name in ['desk.svg','director-desk.svg','owner-desk.svg','edit-bay.svg']:
    path=ROOT/name
    source=path.read_text().replace('#2B3340','#48505a').replace('#212833','#303c48').replace('#191F28','#26313f').replace('#0E1319','#1f3444')
    if name=='desk.svg':
        source=re.sub(r'<!-- studio-detail -->.*?(?=</svg>)','',source,flags=re.S)
        # Accept an already-authored first version while keeping later regeneration idempotent.
        source=re.sub(r'<polygon points="-12.5,-46.6 .*?(?=</svg>)','',source,flags=re.S)
        detail='''<!-- studio-detail --><polygon points="-12.5,-46.6 .8,-53.3 .8,-41 -12.5,-34.4" fill="#324f61"/><path d="M-12.5-38L-7-44-2-43 .8-46v5l-13.3 6.6Z" fill="#688a8a"/><path d="M-32-23l25 12M-32-18l25 12" stroke="#839596" stroke-opacity=".18" stroke-width=".7"/><ellipse cx="21" cy="-21" rx="3.2" ry="1.6" fill="#e9cfaa"/><path d="M18-21v5q3 3 6 0v-5" fill="#c9b493"/>'''
        source=source.replace('</svg>',detail+'</svg>')
    path.write_text(source)
