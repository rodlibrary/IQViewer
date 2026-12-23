"""
US state and county shapes for the choropleth maps, and the matching of the place
names that appear in IQ data (state codes, county names) to those shapes.

The shapes are the TopoJSON files in data/ (see data/README.md). They are decoded
once per process and kept in memory. Nothing here talks to the network.
"""
import functools
import json
import os
import re
import unicodedata

from matplotlib.path import Path

DATA = os.path.join(os.path.dirname(os.path.abspath(__file__)), "data")

# FIPS code -> postal abbreviation (the 50 states and DC; the atlas has no territories)
ABBR = {
    "01": "AL", "02": "AK", "04": "AZ", "05": "AR", "06": "CA", "08": "CO", "09": "CT", "10": "DE", "11": "DC",
    "12": "FL", "13": "GA", "15": "HI", "16": "ID", "17": "IL", "18": "IN", "19": "IA", "20": "KS", "21": "KY",
    "22": "LA", "23": "ME", "24": "MD", "25": "MA", "26": "MI", "27": "MN", "28": "MS", "29": "MO", "30": "MT",
    "31": "NE", "32": "NV", "33": "NH", "34": "NJ", "35": "NM", "36": "NY", "37": "NC", "38": "ND", "39": "OH",
    "40": "OK", "41": "OR", "42": "PA", "44": "RI", "45": "SC", "46": "SD", "47": "TN", "48": "TX", "49": "UT",
    "50": "VT", "51": "VA", "53": "WA", "54": "WV", "55": "WI", "56": "WY",
}
BY_ABBR = {v: k for k, v in ABBR.items()}


def _decode(topo):
    """Absolute coordinates of every arc of a TopoJSON topology."""
    tr = topo.get("transform")
    arcs = []
    for arc in topo["arcs"]:
        x = y = 0
        pts = []
        for dx, dy in arc:
            x += dx
            y += dy
            pts.append((x * tr["scale"][0] + tr["translate"][0], y * tr["scale"][1] + tr["translate"][1]) if tr else (x, y))
        arcs.append(pts)
    return arcs


def _ring(indexes, arcs):
    pts = []
    for i in indexes:
        a = arcs[~i][::-1] if i < 0 else arcs[i]
        pts.extend(a if not pts else a[1:])
    return pts


def _path(geometry, arcs):
    """A matplotlib Path for a Polygon / MultiPolygon geometry (holes included)."""
    if geometry.get("type") not in ("Polygon", "MultiPolygon"):
        return None                       # a place with no shape in the file
    polys = geometry["arcs"] if geometry["type"] == "MultiPolygon" else [geometry["arcs"]]
    verts, codes = [], []
    for poly in polys:
        for ring in poly:
            pts = _ring(ring, arcs)
            if len(pts) < 3:
                continue
            verts.extend(pts)
            codes.extend([Path.MOVETO] + [Path.LINETO] * (len(pts) - 2) + [Path.CLOSEPOLY])
    return Path(verts, codes) if verts else None


@functools.lru_cache(maxsize=None)
def _load(kind):
    """kind 'state' or 'county' -> {'paths': {fips: Path}, 'names': {fips: name}, 'states': [Path]}"""
    fname = "states-albers-10m.json" if kind == "state" else "counties-albers-10m.json"
    with open(os.path.join(DATA, fname)) as fh:
        topo = json.load(fh)
    arcs = _decode(topo)
    main = topo["objects"]["states" if kind == "state" else "counties"]["geometries"]
    paths = {g["id"]: _path(g, arcs) for g in main}
    out = {
        "paths": {k: v for k, v in paths.items() if v is not None},
        "names": {g["id"]: g["properties"]["name"] for g in main},
    }
    state_paths = {g["id"]: _path(g, arcs) for g in topo["objects"]["states"]["geometries"]}
    out["state_paths"] = {k: v for k, v in state_paths.items() if v is not None}
    out["states"] = list(out["state_paths"].values())
    return out


def shapes(kind):
    return _load(kind)


# ---------------------------------------------------------------- matching

def _ascii(s):
    return unicodedata.normalize("NFKD", str(s)).encode("ascii", "ignore").decode()


@functools.lru_cache(maxsize=None)
def _state_names():
    return {re.sub(r"[^a-z]", "", n.lower()): f for f, n in _load("state")["names"].items()}


def state_fips(label):
    """'WV', 'wv', 'West Virginia' or 'W. Virginia' -> '54'; None when it is not a state."""
    s = _ascii(label).strip()
    if not s:
        return None
    up = re.sub(r"[^A-Za-z]", "", s).upper()
    if len(up) == 2 and up in BY_ABBR:
        return BY_ABBR[up]
    key = re.sub(r"[^a-z]", "", s.lower())
    if key in _state_names():
        return _state_names()[key]
    if key in ("washingtondc", "dc"):
        return "11"
    # 'W Virginia', 'N Carolina', ... : expand a leading single-letter direction
    m = re.match(r"^([nsew])\.? ?(\w.*)$", s.lower())
    if m:
        for full in ("north", "south", "west", "east"):
            if full.startswith(m.group(1)):
                k = re.sub(r"[^a-z]", "", full + m.group(2))
                if k in _state_names():
                    return _state_names()[k]
    return None


_SUFFIX = re.compile(r"\b(county|parish|borough|census area|municipio|municipality|city and borough)\b")


def county_key(name):
    """Name as compared: lower case, no punctuation, 'Saint' = 'St', no 'County'/'Parish' suffix."""
    s = _ascii(name).lower().replace("&", " and ")
    s = re.sub(r"[.'`]", "", s)
    s = re.sub(r"\bsaint\b", "st", s)
    s = _SUFFIX.sub(" ", s)
    s = re.sub(r"[^a-z0-9]+", " ", s)
    return s.strip()


@functools.lru_cache(maxsize=None)
def _county_index():
    idx = {}
    for fips, name in _load("county")["names"].items():
        idx.setdefault((fips[:2], county_key(name)), []).append(fips)
    for v in idx.values():
        v.sort()
    return idx


@functools.lru_cache(maxsize=None)
def _county_index_compact():
    """Same index with the spaces removed, so 'De Kalb' finds 'DeKalb'."""
    idx = {}
    for (sf, key), v in _county_index().items():
        idx.setdefault((sf, key.replace(" ", "")), []).extend(v)
    for v in idx.values():
        v.sort()
    return idx


def county_fips(state, name):
    """FIPS of a county from its state (code or name) and name, or None.

    Independent cities share names with counties (Baltimore, Fairfax, Richmond, St. Louis...):
    the plain name means the county; a name ending in 'city' means the city.
    """
    sf = state_fips(state)
    if sf is None or not str(name).strip():
        return None
    idx = _county_index()
    full = county_key(name)
    # "Carson City", "Charles City": the whole name is a place
    for key in (full, re.sub(r"\bcity$", "", full).strip()):
        hit = idx.get((sf, key))
        if hit:
            wants_city = bool(re.search(r"\bcity\s*$", _ascii(name).lower())) and key != full
            return hit[-1] if wants_city else hit[0]
    hit = _county_index_compact().get((sf, full.replace(" ", "")))
    return hit[0] if hit else None
