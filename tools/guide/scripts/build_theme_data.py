"""Everything the guide map needs, in map units (1 unit = 10 m): land, routes, segments, place names.
Writes community-connect/inc/guide/map.json."""
import os
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__))) + '/'   # tools/guide/
os.makedirs(ROOT + 'build', exist_ok=True)
import sys, json, math
sys.path.insert(0, ROOT + 'scripts')
from geo import *
B = ROOT + 'build/'
land = json.load(open(B + 'land.json')); routes = json.load(open(B + 'routes.json')); T = json.load(open(B + 'tracks.json'))
def hav(a, b):
    p1, p2 = math.radians(a[0]), math.radians(b[0])
    h = math.sin((p2 - p1) / 2) ** 2 + math.cos(p1) * math.cos(p2) * math.sin(math.radians(b[1] - a[1]) / 2) ** 2
    return 2 * 6371008.8 * math.asin(math.sqrt(h))
def cum(t):
    c = [0.0]
    for a, b in zip(t, t[1:]): c.append(c[-1] + hav(a, b))
    return c
def near(t, lat, lon, lo=0, hi=None):
    hi = len(t) if hi is None else hi
    return min(range(lo, hi), key=lambda i: hav(t[i], (lat, lon)))
def climb(el, thr=3.0):
    up = 0.0; ref = el[0]
    for e in el:
        if e - ref >= thr: up += e - ref; ref = e
        elif ref - e >= thr: ref = e
    return up
def profile(t, n=90, w=300, h=36):
    c = cum(t); L = c[-1]; out = []; j = 0
    for k in range(n + 1):
        d = L * k / n
        while j < len(c) - 2 and c[j + 1] < d: j += 1
        f = 0 if c[j + 1] == c[j] else (d - c[j]) / (c[j + 1] - c[j])
        out.append(t[j][2] + f * (t[j + 1][2] - t[j][2]))
    lo, hi = min(out), max(max(out), min(out) + 120)      # at least 120 m of range, so a flat ride looks flat
    return 'M' + ' '.join('%.1f %.1f' % (w * k / n, h - (e - lo) / (hi - lo) * (h - 2) - 1) for k, e in enumerate(out)), out
def box(pts):
    xs = [p[0] for p in pts]; ys = [p[1] for p in pts]
    return [round(min(xs)), round(min(ys)), round(max(xs)), round(max(ys))]

items = []
ORDER = ['best-of-ct', 'town-sunrise', 'mental-athletic', 'chappies', 'gravel-group']
# Distance (km) and climbing (m) as each route's Strava page gives them (read 13 Dec 2026), so the card and Strava agree.
STRAVA = {'best-of-ct': (169.9, 2457), 'town-sunrise': (39.1, 682), 'mental-athletic': (93.5, 2120), 'chappies': (50.3, 583), 'gravel-group': (64.3, 1071)}
for key in ORDER:
    r = routes[key]; t = T[key]
    d, _ = profile(t)
    print(f"{key:20} ours {r['km']:6} km {r['up']:5} m | Strava {STRAVA[key][0]:6} km {STRAVA[key][1]:5} m")
    items.append({'id': key, 'kind': 'ride', 'type': r['type'], 'km': STRAVA[key][0], 'up': STRAVA[key][1], 'top': r['top'], 'd': r['d'], 'box': r['box'],
                  'profile': d, 'strava': r['strava']})
    if key == 'best-of-ct':   # show the whole Peninsula, tip included, though the route turns before Cape Point
        cx, cy = xy(-34.3568, 18.4970); bx = items[-1]['box']
        items[-1]['box'] = [bx[0], bx[1], max(bx[2], round(cx) + 30), max(bx[3], round(cy) + 20)]

# ---- segments, cut out of the route files -------------------------------------------------------------
# Where each one starts and ends, and its numbers, as its Strava page gives them (read 13 Dec 2026).
# The line itself is the stretch of our own route between those two points.
ch = T['chappies']; ts = T['town-sunrise']
turn = max(range(450, 700), key=lambda i: ch[i][2])                      # top of Chappies, where CC - FAR turns round
SEGS = [  # id, route, where on the route to look for the start and for the end, start, end, Strava id, km, average grade
    ('hotel-suikerbossie', ch, (0, turn), (0, turn), (-33.983597, 18.358380), (-34.011842, 18.350062), 3688568, 4.26, 3.7),
    ('chappies-hout-bay', ch, (0, turn), (0, turn + 1), (-34.047197, 18.361476), (-34.077731, 18.358235), 3211261, 5.13, 3.6),
    ('suikerbossie-south', ch, (turn, len(ch)), (turn, len(ch)), (-34.028223, 18.349396), (-34.011763, 18.349914), 627076, 1.87, 6.4),
    ('the-scorpion', ts, (100, 300), (545, 610), (-33.941662, 18.377895), (-33.945977, 18.437661), 10860809, 15.30, 2.2),   # ends on the way out along Tafelberg Road
    ('the-glen', ts, (100, 300), (100, 300), (-33.940784, 18.378079), (-33.941870, 18.394057), 628974, 2.14, 8.2),
]
for key, t, r0, r1, start, end, sid, km, grade in SEGS:
    a = near(t, start[0], start[1], r0[0], r0[1])
    b = near(t, end[0], end[1], max(a + 1, r1[0]), r1[1])
    part = t[a:b + 1]; c = cum(part); m = [xy(p[0], p[1]) for p in part]
    items.append({'id': key, 'kind': 'segment', 'type': 'segment', 'km': km, 'grade': grade, 'd': path(simplify(m, 0.5)), 'box': box(m),
                  'strava': 'https://www.strava.com/segments/%d' % sid})
    print(f"{key:20} ours {c[-1]/1000:5.2f} km vs Strava {km:5.2f} km | start off by {hav(part[0], start):4.0f} m, end off by {hav(part[-1], end):4.0f} m")

# ---- names on the map: tier 1 always, tier 2 once you are zoomed in. a = which side of the point the text sits -----
PLACES = [  # name, lat, lon, tier (0 always, 1 unless far out, 2 only close in), kind (town | peak | area | water), anchor
    ('Cape Town', -33.9253, 18.4239, 1, 'town', 'start'), ('Sea Point', -33.9153, 18.3869, 2, 'town', 'end'),
    ('Signal Hill', -33.9178, 18.4030, 2, 'peak', 'start'), ("Lion's Head", -33.9352, 18.3890, 2, 'peak', 'start'),
    ('Kloof Nek', -33.9416, 18.3934, 2, 'town', 'start'), ('Camps Bay', -33.9510, 18.3775, 1, 'town', 'end'),
    ('Table Mountain', -33.9660, 18.4130, 1, 'area', 'middle'), ('Twelve Apostles', -33.9840, 18.3760, 2, 'area', 'middle'),
    ('Llandudno', -34.0080, 18.3415, 2, 'town', 'end'), ('Suikerbossie', -34.0116, 18.3498, 2, 'peak', 'start'),
    ('Hout Bay', -34.0440, 18.3530, 0, 'town', 'end'), ("Chapman's Peak", -34.0880, 18.3600, 1, 'peak', 'end'),
    ('Constantia Nek', -34.0128, 18.4030, 2, 'town', 'start'), ('Constantia', -34.0260, 18.4250, 2, 'area', 'middle'),
    ('Kirstenbosch', -33.9880, 18.4320, 2, 'town', 'start'), ('Tokai', -34.0600, 18.4330, 2, 'area', 'middle'),
    ('Noordhoek', -34.1050, 18.3790, 2, 'town', 'start'), ('Kommetjie', -34.1400, 18.3285, 2, 'town', 'end'),
    ('Muizenberg', -34.1080, 18.4700, 0, 'town', 'start'), ('Fish Hoek', -34.1360, 18.4310, 2, 'town', 'start'),
    ("Simon's Town", -34.1930, 18.4340, 0, 'town', 'start'), ('Scarborough', -34.2000, 18.3730, 2, 'town', 'end'),
    ('Cape Point', -34.3568, 18.4970, 0, 'town', 'start'),
    ('Atlantic Ocean', -33.9950, 18.2450, 0, 'water', 'middle'), ('False Bay', -34.2200, 18.5600, 0, 'water', 'middle'),
    ('Table Bay', -33.8800, 18.4500, 2, 'water', 'middle'),
]
places = [{'n': n, 'x': round(xy(la, lo)[0]), 'y': round(xy(la, lo)[1]), 't': t, 'k': k, 'a': a} for n, la, lo, t, k, a in PLACES]
st = T['chappies'][0]; sx, sy = xy(st[0], st[1])
out = {'w': land['w'], 'h': land['h'], 'unit_m': U, 'land': land['land'], 'lakes': land['lakes'], 'c': land['c'], 'ci': land['ci'],
       'items': items, 'places': places, 'start': [round(sx), round(sy)]}
p = os.path.normpath(ROOT + '../../community-connect/inc/guide/map.json')
json.dump(out, open(p, 'w'), separators=(',', ':'), ensure_ascii=False)
print(p, os.path.getsize(p), 'bytes')
