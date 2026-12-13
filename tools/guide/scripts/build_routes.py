import os
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__))) + '/'   # tools/guide/
os.makedirs(ROOT + 'build', exist_ok=True)
import sys, json, re, math
import numpy as np
sys.path.insert(0, ROOT + 'scripts')
from geo import *
G = ROOT + 'gpx/'
ROUTES = [  # key, file, type
    ('best-of-ct', 'best-of-ct.gpx', 'road'),
    ('town-sunrise', 'town-sunrise-ride.gpx', 'road'),
    ('mental-athletic', 'mental-athletic-challenge.gpx', 'gravel'),
    ('chappies', 'chappies-and-back.gpx', 'road'),
    ('gravel-group', 'gravel-group-ride.gpx', 'gravel'),
]
def read(f):
    s = open(G + f, encoding='utf-8').read()
    pts = [(float(a), float(b), float(e)) for a, b, e in re.findall(r'<trkpt lat="([-\d.]+)" lon="([-\d.]+)">\s*<ele>([-\d.]+)</ele>', s)]
    link = re.search(r'<link href="(https://www\.strava\.com/routes/\d+)"', s).group(1)
    return pts, link
def hav(a, b):
    p1, p2 = math.radians(a[0]), math.radians(b[0])
    h = math.sin((p2 - p1) / 2) ** 2 + math.cos(p1) * math.cos(p2) * math.sin(math.radians(b[1] - a[1]) / 2) ** 2
    return 2 * 6371008.8 * math.asin(math.sqrt(h))
def climb(el, thr=3.0):
    up = 0.0; ref = el[0]
    for e in el:
        if e - ref >= thr: up += e - ref; ref = e
        elif ref - e >= thr: ref = e
    return up
elev = np.load(ROOT + 'build/elev.npy')
out = {}
for key, f, typ in ROUTES:
    pts, link = read(f)
    cum = [0.0]
    for a, b in zip(pts, pts[1:]): cum.append(cum[-1] + hav(a, b))
    m = [xy(p[0], p[1]) for p in pts]
    s = simplify(m, 0.7)
    xs = [p[0] for p in m]; ys = [p[1] for p in m]
    # how well does the terrain model agree with the route's own elevations? (checks that map and routes line up)
    r = np.clip(np.round([(LAT1 - p[0]) * 3600 for p in pts]).astype(int), 0, elev.shape[0] - 1); c = np.clip(np.round([(p[1] - LON0) * 3600 for p in pts]).astype(int), 0, elev.shape[1] - 1)
    corr = float(np.corrcoef(elev[r, c], [p[2] for p in pts])[0, 1])
    out[key] = {'type': typ, 'strava': link, 'km': round(cum[-1] / 1000, 1), 'up': round(climb([p[2] for p in pts])), 'top': round(max(p[2] for p in pts)),
                'd': path(s), 'box': [round(min(xs)), round(min(ys)), round(max(xs)), round(max(ys))], 'start': [round(m[0][0]), round(m[0][1])]}
    print(f"{key:16} {out[key]['km']:6} km  {out[key]['up']:5} m up  top {out[key]['top']:4} m  pts {len(pts)}->{len(s)}  d {len(out[key]['d'])}  terrain match r={corr:.3f}  box {out[key]['box']}")
json.dump(out, open(ROOT + 'build/routes.json', 'w'), separators=(',', ':'))
json.dump({k: [[p[0], p[1], p[2]] for p in read(f)[0]] for k, f, _ in ROUTES}, open(ROOT + 'build/tracks.json', 'w'))
