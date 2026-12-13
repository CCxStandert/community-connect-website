import os
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__))) + '/'   # tools/guide/
os.makedirs(ROOT + 'build', exist_ok=True)
import sys, json, math
import numpy as np, cv2, tifffile
from skimage import measure
sys.path.insert(0, ROOT + 'scripts')
from geo import *
D = ROOT + 'dem/'
# --- water mask, 1 arc-second (about 30 m): 0 land, 1 sea, 2 river, 3 lake
n = tifffile.imread(D + 'ASTWBDV001_S34E018_att.tif'); s = tifffile.imread(D + 'ASTWBDV001_S35E018_att.tif')
att = np.vstack([n[:-1], s])                       # rows from lat -33 down to -35, lon 18..19
def crop(arr, top, left, per_deg):
    r0 = int(round((top - LAT1) * per_deg)); r1 = int(round((top - LAT0) * per_deg))
    c0 = int(round((LON0 - left) * per_deg)); c1 = int(round((LON1 - left) * per_deg))
    return arr[r0:r1 + 1, c0:c1 + 1]
a = crop(att, -33.0, 18.0, 3600)
print('mask', a.shape, 'values', {int(v): int((a == v).sum()) for v in np.unique(a)})
sea = (a == 1).astype(np.uint8)
# keep only sea that connects to the open ocean (drops mislabelled specks inland), lakes and rivers stay as inland water
num, lab, stats, _ = cv2.connectedComponentsWithStats(sea, connectivity=4)
big = [i for i in range(1, num) if stats[i, cv2.CC_STAT_AREA] > 20000]
sea = np.isin(lab, big)
inland = ((a == 3) | (a == 2) | ((a == 1) & ~sea))
num, lab, stats, _ = cv2.connectedComponentsWithStats(inland.astype(np.uint8), connectivity=8)
inland = np.isin(lab, [i for i in range(1, num) if stats[i, cv2.CC_STAT_AREA] >= 60])   # ponds under ~5 ha are noise at this scale
land = (~sea).astype(np.float32)
def rings(mask_f, level, tol, min_len):
    f = cv2.GaussianBlur(mask_f, (0, 0), 1.1)
    f = np.pad(f, 1, constant_values=0)            # close shapes at the frame
    out = []
    for c in measure.find_contours(f, level):
        rr, cc = c[:, 0] - 1, c[:, 1] - 1
        lat = LAT1 - rr / 3600.0; lon = LON0 + cc / 3600.0
        pts = [xy(la, lo) for la, lo in zip(lat, lon)]
        L = sum(math.dist(p, q) for p, q in zip(pts, pts[1:]))
        if L < min_len: continue
        pts = simplify(pts, tol)
        if len(pts) >= 4: out.append(pts)
    return out
land_r = rings(land, .5, 1.0, 80)
lake_r = rings(inland.astype(np.float32), .5, 1.0, 60)
print('land rings', len(land_r), 'pts', sum(map(len, land_r)), '| inland water', len(lake_r), 'pts', sum(map(len, lake_r)))
# --- elevation, 3 arc-second SRTM (about 90 m), top-left 15E 30S
dem = tifffile.imread(D + 'srtm_40_19.tif')
print('dem', dem.shape, dem.dtype)
e = crop(dem, -30.0, 15.0, 1200).astype(np.float32)
e[e < -100] = 0
F = 3
e = cv2.resize(e, (a.shape[1], a.shape[0]), interpolation=cv2.INTER_CUBIC)
e = cv2.GaussianBlur(e, (0, 0), 1.6)
e[sea] = np.minimum(e[sea], 0)
print('elevation max', float(e.max()))
minor, major = [], []
for lev in range(100, 1100, 100):
    for c in measure.find_contours(e, lev):
        lat = LAT1 - c[:, 0] / 3600.0; lon = LON0 + c[:, 1] / 3600.0
        pts = [xy(la, lo) for la, lo in zip(lat, lon)]
        L = sum(math.dist(p, q) for p, q in zip(pts, pts[1:]))
        if L < 70: continue
        pts = simplify(pts, 1.6)
        (major if lev % 500 == 0 else minor).append(pts)
print('contours minor', len(minor), sum(map(len, minor)), 'major', len(major), sum(map(len, major)))
out = {
    'w': W, 'h': H,
    'land': ''.join(path(r, True) for r in land_r),
    'lakes': ''.join(path(r, True) for r in lake_r),
    'c': ''.join(path(r) for r in minor),
    'ci': ''.join(path(r) for r in major),
}
json.dump(out, open(ROOT + 'build/land.json', 'w'), separators=(',', ':'))
print({k: (len(v) if isinstance(v, str) else v) for k, v in out.items()})
np.save(ROOT + 'build/elev.npy', e.astype(np.float32))
