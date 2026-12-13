"""Shared map frame for the Cape Town guide: lat/lon -> map units (1 unit = 10 m, y down)."""
import math
LON0, LON1 = 18.02, 18.80
LAT0, LAT1 = -34.44, -33.78          # south, north
K = math.cos(math.radians(-34.13))
M_PER_DEG = 111200.0
U = 10.0                              # metres per map unit
W = round((LON1 - LON0) * K * M_PER_DEG / U)
H = round((LAT1 - LAT0) * M_PER_DEG / U)
def xy(lat, lon):
    return ((lon - LON0) * K * M_PER_DEG / U, (LAT1 - lat) * M_PER_DEG / U)
def simplify(pts, tol):
    """Douglas-Peucker on a list of (x, y)."""
    if len(pts) < 3: return list(pts)
    keep = [False] * len(pts); keep[0] = keep[-1] = True
    stack = [(0, len(pts) - 1)]
    while stack:
        a, b = stack.pop()
        ax, ay = pts[a]; bx, by = pts[b]; dx, dy = bx - ax, by - ay; L = dx * dx + dy * dy
        best, bi = 0.0, -1
        for i in range(a + 1, b):
            px, py = pts[i]
            if L == 0: d = (px - ax) ** 2 + (py - ay) ** 2
            else:
                t = max(0.0, min(1.0, ((px - ax) * dx + (py - ay) * dy) / L))
                d = (px - ax - t * dx) ** 2 + (py - ay - t * dy) ** 2
            if d > best: best, bi = d, i
        if best > tol * tol:
            keep[bi] = True; stack.append((a, bi)); stack.append((bi, b))
    return [p for p, k in zip(pts, keep) if k]
def path(pts, close=False):
    """Compact SVG path: absolute start, relative integer steps."""
    q = [(round(x), round(y)) for x, y in pts]
    out = [q[0]]
    for p in q[1:]:
        if p != out[-1]: out.append(p)
    if len(out) < 2: return ''
    d = 'M%d %d' % out[0] + 'l'
    prev = out[0]; parts = []
    for p in out[1:]:
        parts.append('%d %d' % (p[0] - prev[0], p[1] - prev[1])); prev = p
    return d + ' '.join(parts).replace(' -', '-') + ('z' if close else '')
