# The map on "Riding in Cape Town"

`community-connect/inc/guide/map.json` holds everything the page's map draws: the coast, lakes and contour
lines of the Peninsula, our five routes, the five segments, and the place names. It is built here, not on the site.

    python3 scripts/build_land.py         # coast, lakes, contours        -> build/land.json, build/elev.npy
    python3 scripts/build_routes.py       # the five routes from gpx/     -> build/routes.json, build/tracks.json
    python3 scripts/build_theme_data.py   # segments, names, the numbers  -> community-connect/inc/guide/map.json

Needs Python with numpy, opencv, scikit-image and tifffile.

**Routes** (`gpx/`): exported from our public Strava routes. To change a route, export it again, replace the file
and run the last two scripts.

**Segments**: each is the stretch of one of our routes between the start and end point its Strava page gives.
Those points, and the distance, climbing and average grade shown on the cards, are written in
`build_theme_data.py` (read from Strava on 13 Dec 2026). The words on the cards are on the page itself.

**Terrain** (`dem/`, not in the repo, about 80 MB):
- `srtm_40_19.tif`: SRTM 90 m, version 4, CGIAR-CSI (NASA data, hole-filled). Free for non-commercial use with credit.
- `ASTWBDV001_S34E018_att.tif`, `ASTWBDV001_S35E018_att.tif`: ASTER Global Water Bodies Database (NASA, METI).

One map unit is 10 m. The frame (18.02–18.80° E, 33.78–34.44° S) is set in `scripts/geo.py`.
