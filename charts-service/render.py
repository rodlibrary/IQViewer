"""
Draws CCDT charts with matplotlib.

Input is the already-aggregated result of one SQL query (see
app/Libraries/Charts/ChartQueryBuilder.php::shape) - never raw records:

    {
      "chart": "line|bar|hbar|stacked|hist|heatmap|map",
      "title": "...", "x_label": "...", "y_label": "...", "footnote": "...",
      "x_kind": "time|category|number", "bucket": "month|year|null",
      "x": ["201701", ...],                       # labels, one per column
      "series": [{"name": "usmail", "values": [12, null, 7, ...]}, ...]
    }

The Figure API is used instead of pyplot so there is no global state and
rendering is safe from several threads.

Heatmaps may also carry "palette": "diverging" (colours centred on zero, for sentiment) and
"scale": "row" (each row coloured against its own peak). A "map" has no x / series; it carries
"geo": "state|county", "agg": "sum|mean", an optional "region" (a state, to zoom a county map to it) and "places": [{"name": "WV", "state": null, "value": 12, "n": 12}]
(for counties "name" is the county and "state" its state), and is drawn as a choropleth (see geo.py).

Colors: the validated categorical palette (slots in fixed order, never cycled),
a one-hue blue ramp for the heatmap, and recessive grid / axes. Series beyond
MAX_SERIES are rejected: the PHP side already folds them into "Other", which is
drawn in neutral gray.
"""
import io
import math
import datetime as dt

from matplotlib.backends.backend_agg import FigureCanvasAgg
from matplotlib.collections import PathCollection
from matplotlib.colors import LinearSegmentedColormap, Normalize
from matplotlib.patches import Patch
from matplotlib.path import Path
from matplotlib.figure import Figure
from matplotlib.ticker import FuncFormatter, MaxNLocator
import matplotlib.dates as mdates

import geo

CHARTS = ("line", "bar", "hbar", "stacked", "hist", "heatmap", "map")

MAX_X = 2500
MAX_SERIES = 12
MAX_CELLS = 5000
HEAT_MAX_ROWS = 100       # heatmaps may have far more rows than the other multi-series charts (99 Iowa counties)
HEAT_MAX_CELLS = 12000
MAX_PLACES = 5000         # states / counties on one map

SURFACE = "#fcfcfb"
INK = "#0b0b0b"
INK2 = "#52514e"
MUTED = "#898781"
GRID = "#e1e0d9"
BASELINE = "#c3c2b7"
# categorical slots 1-8 (validated: adjacent CVD dE >= 9.1, normal-vision dE >= 19.6)
CATEGORICAL = ["#2a78d6", "#eb6834", "#1baf7a", "#eda100", "#e87ba4", "#008300", "#6250d6", "#e34948"]
OTHER_COLOR = "#898781"
# sequential blue, steps 100 -> 700
SEQ = ["#cde2fb", "#9ec5f4", "#6da7ec", "#3987e5", "#256abf", "#184f95", "#0d366b"]
# diverging orange <-> blue (colour-vision safe), neutral in the middle; for values around zero such as sentiment
DIV = ["#b8431f", "#e27a4e", "#f3b998", "#f1efe9", "#a8c8ee", "#5b9be0", "#1f5fb3"]
HEAT_MISSING = "#f0efec"
NO_DATA = "#d6d5ce"        # darker than HEAT_MISSING: the middle of the diverging ramp is almost white


class RenderError(ValueError):
    """The payload cannot be drawn; the message is safe to return to the caller."""


def _color(i, name):
    return OTHER_COLOR if name == "Other" else CATEGORICAL[i % len(CATEGORICAL)]


def _validate(p):
    if p.get("chart") not in CHARTS:
        raise RenderError("unknown chart type")
    if p["chart"] == "map":
        if p.get("geo") not in ("state", "county"):
            raise RenderError("a map needs geo 'state' or 'county'")
        places = p.get("places") or []
        if not places:
            raise RenderError("nothing to draw")
        if len(places) > MAX_PLACES:
            raise RenderError("too many places (%d, max %d)" % (len(places), MAX_PLACES))
        return
    x = p.get("x") or []
    series = p.get("series") or []
    if not x or not series:
        raise RenderError("nothing to draw")
    heat = p["chart"] == "heatmap"
    if len(x) > MAX_X:
        raise RenderError("too many points (%d, max %d)" % (len(x), MAX_X))
    if len(series) > (HEAT_MAX_ROWS if heat else MAX_SERIES):
        raise RenderError("too many series (%d, max %d)" % (len(series), HEAT_MAX_ROWS if heat else MAX_SERIES))
    if len(x) * len(series) > (HEAT_MAX_CELLS if heat else MAX_CELLS):
        raise RenderError("too many cells")
    for s in series:
        if len(s["values"]) != len(x):
            raise RenderError("series '%s' has %d values for %d x labels" % (s["name"], len(s["values"]), len(x)))
    if heat and len(series) < 2:
        raise RenderError("a heatmap needs at least two rows")


def _num(v):
    return float("nan") if v is None else float(v)


def _time_labels(x, bucket):
    """'201703' -> date(2017, 3, 1); '2017' -> date(2017, 1, 1)."""
    out = []
    for k in x:
        k = str(k)
        if bucket == "year":
            out.append(dt.date(int(k), 1, 1))
        else:
            out.append(dt.date(int(k[:4]), int(k[4:6]), 1))
    return out


def _text_labels(x, kind, bucket):
    if kind == "time":
        if bucket == "year":
            return [str(k) for k in x]
        return ["%s-%s" % (str(k)[:4], str(k)[4:6]) for k in x]
    return [str(k) for k in x]


def _int_axis(series):
    for s in series:
        for v in s["values"]:
            if v is not None and abs(v - round(v)) > 1e-9:
                return False
    return True


def _decimals(series):
    """0 for whole numbers, 2 when every value is small (averages such as sentiment), else 1."""
    if _int_axis(series):
        return 0
    big = max((abs(v) for s in series for v in s["values"] if v is not None), default=0)
    return 2 if big < 10 else 1


def _value_axis(axis, series):
    integer = _int_axis(series)
    axis.set_major_formatter(_fmt(integer, _decimals(series)))
    axis.set_major_locator(MaxNLocator(nbins=6, integer=integer))


def _fmt(integer, decimals=1):
    if integer:
        return FuncFormatter(lambda v, _: "{:,.0f}".format(v))
    pattern = "{:,.%df}" % decimals
    return FuncFormatter(lambda v, _: pattern.format(v))


def _chrome(fig, ax, p, grid_axis="y"):
    fig.patch.set_facecolor(SURFACE)
    ax.set_facecolor(SURFACE)
    fig.suptitle(p.get("title") or "", x=0.01, y=0.99, ha="left", va="top", fontsize=12.5, fontweight="bold", color=INK)
    for side in ("top", "right"):
        ax.spines[side].set_visible(False)
    for side in ("left", "bottom"):
        ax.spines[side].set_color(BASELINE)
    ax.tick_params(colors=MUTED, length=0, labelsize=9)
    if grid_axis:
        ax.grid(axis=grid_axis, color=GRID, linewidth=0.8)
        ax.set_axisbelow(True)
    if p.get("footnote"):
        fig.text(0.01, 0.012, p["footnote"], ha="left", va="bottom", fontsize=8, color=MUTED)


def _legend(ax, series):
    handles, labels = ax.get_legend_handles_labels()
    if len(series) >= 2 and handles:
        leg = ax.legend(handles, labels, frameon=False, ncol=min(len(labels), 4), loc="lower left",
                        bbox_to_anchor=(0, 1.0), fontsize=9, handlelength=1.4, borderaxespad=0.2)
        for t in leg.get_texts():
            t.set_color(INK2)


def _thin(ax, n, axis="x", target=12):
    """Show about `target` category labels on a crowded axis."""
    if n <= target:
        return
    step = int(math.ceil(n / float(target)))
    ticks = ax.get_xticks() if axis == "x" else ax.get_yticks()
    labels = [t.get_text() for t in (ax.get_xticklabels() if axis == "x" else ax.get_yticklabels())]
    keep = [i for i in range(n) if i % step == 0]
    if axis == "x":
        ax.set_xticks(keep)
        ax.set_xticklabels([labels[i] if i < len(labels) else "" for i in keep])


def _direct_labels(ax, xs, series, colors):
    """Label line ends (<= 4 series), pushing labels apart so they never overlap."""
    if len(series) > 4:
        return
    ends = []
    for s, c in zip(series, colors):
        last = None
        for i in range(len(s["values"]) - 1, -1, -1):
            if s["values"][i] is not None:
                last = i
                break
        if last is not None:
            ends.append([s["values"][last], xs[last], s["name"], c])
    if not ends:
        return
    ymin, ymax = ax.get_ylim()
    gap = (ymax - ymin) * 0.055
    ends.sort(key=lambda e: e[0])
    pos = [e[0] for e in ends]
    for i in range(1, len(pos)):
        if pos[i] - pos[i - 1] < gap:
            pos[i] = pos[i - 1] + gap
    for e, y in zip(ends, pos):
        ax.plot([e[1]], [e[0]], marker="o", markersize=5, color=e[3], markeredgecolor=SURFACE, markeredgewidth=1.5, linestyle="none")
        ax.annotate(e[2], xy=(e[1], e[0]), xytext=(8, (y - e[0]) / (ymax - ymin) * ax.get_window_extent().height * 72.0 / ax.figure.dpi),
                    textcoords="offset points", va="center", fontsize=8.5, color=INK2, annotation_clip=False)


def _line(fig, ax, p):
    series = p["series"]
    xs = _time_labels(p["x"], p.get("bucket")) if p["x_kind"] == "time" else [float(k) for k in p["x"]]
    colors = [_color(i, s["name"]) for i, s in enumerate(series)]
    for s, c in zip(series, colors):
        ax.plot(xs, [_num(v) for v in s["values"]], color=c, linewidth=2, label=s["name"], solid_capstyle="round")
    if len(xs) == 1:
        for s, c in zip(series, colors):
            ax.plot(xs, [_num(v) for v in s["values"]], marker="o", markersize=6, color=c, linestyle="none")
    ax.set_ylim(bottom=0)
    ax.yaxis.set_major_formatter(_fmt(_int_axis(series), _decimals(series)))
    ax.yaxis.set_major_locator(MaxNLocator(nbins=6, integer=_int_axis(series)))
    if p["x_kind"] == "time":
        loc = mdates.AutoDateLocator(minticks=4, maxticks=10)
        ax.xaxis.set_major_locator(loc)
        ax.xaxis.set_major_formatter(mdates.ConciseDateFormatter(loc))
    ax.margins(x=0.02)
    _direct_labels(ax, xs, series, colors)
    if len(series) >= 2:
        _legend(ax, series)


def _bar(fig, ax, p, horizontal=False):
    s = p["series"][0]
    labels = _text_labels(p["x"], p["x_kind"], p.get("bucket"))
    vals = [0 if v is None else v for v in s["values"]]
    pos = list(range(len(vals)))
    color = CATEGORICAL[0]
    if horizontal:
        ax.barh(pos, vals, color=color, height=0.66, edgecolor=SURFACE, linewidth=1)
        ax.set_yticks(pos)
        ax.set_yticklabels(labels)
        ax.invert_yaxis()
        ax.grid(axis="y", visible=False)
        ax.grid(axis="x", color=GRID, linewidth=0.8)
        _value_axis(ax.xaxis, [s])
        top = max(vals) if vals else 1
        for i, v in enumerate(vals):
            ax.text(v + top * 0.01, i, ("{:,.%df}" % _decimals([s])).format(v),
                    va="center", ha="left", fontsize=8.5, color=INK2)
        ax.set_xlim(0, top * 1.12 if top else 1)
        ax.tick_params(axis="y", labelsize=9)
    else:
        dense = len(vals) > 40
        ax.bar(pos, vals, color=color, width=0.92 if dense else 0.7,
               edgecolor="none" if dense else SURFACE, linewidth=0 if dense else 1)
        ax.set_xticks(pos)
        ax.set_xticklabels(labels, rotation=45 if len(labels) > 8 else 0, ha="right" if len(labels) > 8 else "center")
        _thin(ax, len(labels))
        _value_axis(ax.yaxis, [s])
        ax.set_ylim(bottom=0)


def _stacked(fig, ax, p):
    series = p["series"]
    labels = _text_labels(p["x"], p["x_kind"], p.get("bucket"))
    pos = list(range(len(labels)))
    bottoms = [0.0] * len(labels)
    # a 1px surface gap between segments reads well up to ~40 bars; beyond that it
    # would eat the bars, so crowded charts draw touching bars with no outline
    dense = len(labels) > 40
    for i, s in enumerate(series):
        vals = [0 if v is None else v for v in s["values"]]
        ax.bar(pos, vals, bottom=bottoms, color=_color(i, s["name"]), width=0.92 if dense else 0.8,
               edgecolor="none" if dense else SURFACE, linewidth=0 if dense else 1, label=s["name"])
        bottoms = [b + v for b, v in zip(bottoms, vals)]
    ax.set_xticks(pos)
    ax.set_xticklabels(labels, rotation=45 if len(labels) > 8 else 0, ha="right" if len(labels) > 8 else "center")
    _thin(ax, len(labels))
    _value_axis(ax.yaxis, series)
    ax.set_ylim(bottom=0)
    _legend(ax, series)


def _hist(fig, ax, p):
    s = p["series"][0]
    xs = [float(k) for k in p["x"]]
    vals = [0 if v is None else v for v in s["values"]]
    width = (xs[1] - xs[0]) if len(xs) > 1 else 1.0
    ax.bar(xs, vals, width=width * 0.94, align="edge", color=CATEGORICAL[0], edgecolor=SURFACE, linewidth=0.5)
    _value_axis(ax.yaxis, [s])
    ax.xaxis.set_major_locator(MaxNLocator(nbins=10, integer=True))
    ax.set_ylim(bottom=0)
    ax.margins(x=0.01)


def _cmap(diverging):
    cmap = LinearSegmentedColormap.from_list("iq_div" if diverging else "iq_seq", DIV if diverging else SEQ)
    return cmap.with_extremes(bad=NO_DATA if diverging else HEAT_MISSING)


def _short(name, n=30):
    name = str(name)
    return name if len(name) <= n else name[: n - 1] + "\u2026"


def _heatmap(fig, ax, p):
    """Rows = series (e.g. topics), columns = x (e.g. months).

    palette 'diverging' centres the colours on zero (sentiment); scale 'row' colours each
    row against its own peak so quiet topics are visible next to busy ones (the cell
    labels and the numbers table still show the real values).
    """
    import numpy as np
    series = p["series"]
    labels = _text_labels(p["x"], p["x_kind"], p.get("bucket"))
    data = np.array([[_num(v) for v in s["values"]] for s in series], dtype=float)
    diverging = p.get("palette") == "diverging"
    by_row = p.get("scale") == "row" and not diverging
    cmap = _cmap(diverging)
    shown = data.copy()
    if by_row:
        peak = np.nanmax(np.where(np.isfinite(data), data, -np.inf), axis=1)
        peak = np.where(np.isfinite(peak) & (peak > 0), peak, 1.0)
        shown = data / peak[:, None]
    # the folded "Other" row is a sum of many small rows; letting it set the scale would wash out the rest
    keep = np.array([s["name"] != "Other" for s in series])
    if not keep.any():
        keep[:] = True
    scale_from = shown[keep]
    finite = np.isfinite(scale_from)
    if diverging:
        m = float(np.nanmax(np.abs(scale_from))) if finite.any() else 1.0
        norm = Normalize(-m if m > 0 else -1, m if m > 0 else 1, clip=True)
    elif by_row:
        norm = Normalize(0, 1, clip=True)
    else:
        hi = float(np.nanmax(scale_from)) if finite.any() else 1.0
        norm = Normalize(0, hi if hi > 0 else 1, clip=True)
    im = ax.imshow(np.ma.masked_invalid(shown), aspect="auto", cmap=cmap, norm=norm, interpolation="nearest")
    ax.set_xticks(range(len(labels)))
    ax.set_xticklabels(labels, rotation=45 if len(labels) > 8 else 0, ha="right" if len(labels) > 8 else "center")
    _thin(ax, len(labels))
    ax.set_yticks(range(len(series)))
    ax.set_yticklabels([_short(s["name"]) for s in series], fontsize=9 if len(series) <= 20 else (8 if len(series) <= 45 else 7))
    for side in ("left", "bottom"):
        ax.spines[side].set_visible(False)
    ax.grid(False)
    cb = fig.colorbar(im, ax=ax, fraction=0.025, pad=0.02)
    cb.outline.set_visible(False)
    cb.ax.tick_params(colors=MUTED, labelsize=8, length=0)
    if by_row:
        cb.ax.yaxis.set_major_formatter(FuncFormatter(lambda v, _: "{:.0%}".format(v)))
        cb.set_label("share of the row's peak", color=INK2, fontsize=8)
    else:
        _value_axis(cb.ax.yaxis, series)
    if data.size <= 120:
        dec = _decimals(series)
        for r in range(data.shape[0]):
            for c in range(data.shape[1]):
                v = data[r, c]
                if np.isfinite(v):
                    dark = norm(shown[r, c]) > 0.72 or (diverging and norm(shown[r, c]) < 0.18)
                    ax.text(c, r, ("{:,.%df}" % dec).format(v), ha="center", va="center", fontsize=8,
                            color="#ffffff" if dark else INK)


def _centroid(path):
    """Centre of a state's largest ring (so FL is labelled on land and HI on the Big Island)."""
    import numpy as np
    best, best_area = None, -1.0
    start = 0
    for i, c in enumerate(path.codes):
        if c == Path.CLOSEPOLY:
            ring = path.vertices[start:i]
            start = i + 1
            if len(ring) < 3:
                continue
            x, y = ring[:, 0], ring[:, 1]
            cross = x * np.roll(y, -1) - np.roll(x, -1) * y
            area = cross.sum() / 2.0
            if abs(area) > best_area and abs(area) > 1e-9:
                best_area = abs(area)
                best = (((x + np.roll(x, -1)) * cross).sum() / (6 * area), ((y + np.roll(y, -1)) * cross).sum() / (6 * area), x.max() - x.min())
    return best


def _text_on(hex_color):
    """White on dark fills, dark grey on light ones (relative luminance of the fill)."""
    r, g, b = (int(hex_color[i:i + 2], 16) / 255.0 for i in (1, 3, 5))
    lin = [c / 12.92 if c <= 0.03928 else ((c + 0.055) / 1.055) ** 2.4 for c in (r, g, b)]
    return "#ffffff" if 0.2126 * lin[0] + 0.7152 * lin[1] + 0.0722 * lin[2] < 0.22 else INK2


def _class_breaks(values, diverging, classes=6):
    """Break points between colour classes: quantiles of the values (skewed counts), or equal steps around zero."""
    import numpy as np
    vals = np.array(sorted(values), dtype=float)
    if diverging:
        m = float(np.max(np.abs(vals))) or 1.0
        return list(np.linspace(-m, m, 8)[1:-1])           # 7 classes
    uniq = sorted(set(vals.tolist()))
    if len(uniq) <= classes:
        return [(a + b) / 2.0 for a, b in zip(uniq, uniq[1:])]
    cuts = sorted(set(np.quantile(vals, [i / float(classes) for i in range(1, classes)]).tolist()))
    return cuts


def _fmt_range(lo, hi, dec):
    f = "{:,.%df}" % dec
    if lo is None:
        return "up to " + f.format(hi)
    if hi is None:
        return f.format(lo) + " or more"
    return f.format(lo) + " to " + f.format(hi)


def _map(fig, ax, p):
    """Choropleth of US states or counties. See geo.py for how place names are matched."""
    import numpy as np
    kind = p["geo"]
    shp = geo.shapes(kind)
    diverging = p.get("palette") == "diverging"
    mean = p.get("agg") == "mean"
    region = None
    if p.get("region"):
        if kind != "county":
            raise RenderError("zooming to one state only works on county maps")
        region = geo.state_fips(p["region"])
        if region is None:
            raise RenderError("unknown state to zoom to: %s" % p["region"])

    sums, weights = {}, {}
    unmatched = 0
    for pl in p["places"]:
        fips = geo.state_fips(pl["name"]) if kind == "state" else geo.county_fips(pl.get("state") or "", pl["name"])
        if fips is not None and region is not None and fips[:2] != region:
            continue                       # a county of another state: not part of this map
        if fips is None or fips not in shp["paths"]:
            unmatched += 1
            continue
        w = float(pl.get("n") or 1) if mean else 1.0
        sums[fips] = sums.get(fips, 0.0) + float(pl["value"]) * w
        weights[fips] = weights.get(fips, 0.0) + w
    values = {f: (sums[f] / weights[f] if mean else sums[f]) for f in sums}
    if not values:
        raise RenderError("none of the places could be matched to the map (use state codes or names%s)" %
                          (", and county names with their state" if kind == "county" else ""))

    cuts = _class_breaks(values.values(), diverging)
    colors_seq = DIV if diverging else SEQ
    n_classes = len(cuts) + 1
    # spread the classes over the ramp
    ramp = [colors_seq[round(i * (len(colors_seq) - 1) / max(n_classes - 1, 1))] for i in range(n_classes)]
    all_vals = list(values.values())
    dec = 0 if all(abs(v - round(v)) < 1e-9 for v in all_vals) else (2 if max(abs(v) for v in all_vals) < 10 else 1)

    def klass(v):
        return int(np.searchsorted(cuts, v, side="right"))

    ids = [f for f in shp["paths"] if region is None or f.startswith(region)]
    face = [ramp[klass(values[f])] if f in values else NO_DATA for f in ids]
    edge = SURFACE if kind == "county" else "#ffffff"
    ax.add_collection(PathCollection([shp["paths"][f] for f in ids], facecolors=face, edgecolors=edge,
                                     linewidths=0.15 if kind == "county" else 0.6))
    if kind == "county":
        outlines = [shp["state_paths"][region]] if region else shp["states"]
        ax.add_collection(PathCollection(outlines, facecolors="none", edgecolors="#9b9a93",
                                         linewidths=1.0 if region else 0.5))

    allv = np.concatenate([np.array(pa.vertices) for pa in (outlines if kind == "county" else shp["states"])])
    pad = 3 if region else 4
    ax.set_xlim(allv[:, 0].min() - pad, allv[:, 0].max() + pad)
    ax.set_ylim(allv[:, 1].max() + pad, allv[:, 1].min() - pad)      # y grows downwards in the projected file
    ax.set_aspect("equal")
    ax.axis("off")

    if region is not None and len(ids) <= 130:
        # a single state: name every county, with its value underneath
        for f in ids:
            c = _centroid(shp["paths"][f])
            if c is None:
                continue
            name = _short(shp["names"][f], 14)
            if f in values:
                txt = name + "\n" + ("{:,.%df}" % dec).format(values[f])
                ink = _text_on(ramp[klass(values[f])])
            else:
                txt, ink = name, INK2
            ax.text(c[0], c[1], txt, ha="center", va="center", fontsize=5, linespacing=1.1, color=ink)
    if kind == "state":
        for f, pa in shp["paths"].items():
            c = _centroid(pa)
            if c is not None and c[2] > 30 and f in geo.ABBR:
                cx, cy = c[0], c[1]
                ink = _text_on(ramp[klass(values[f])]) if f in values else INK2
                ax.text(cx, cy, geo.ABBR[f], ha="center", va="center", fontsize=7, color=ink)

    handles, names = [], []
    lo = None
    for i in range(n_classes):
        hi = cuts[i] if i < len(cuts) else None
        handles.append(Patch(facecolor=ramp[i], edgecolor="none"))
        if n_classes == 1:
            names.append(("{:,.%df}" % dec).format(all_vals[0]))
        else:
            names.append(_fmt_range(lo, hi, dec))
        lo = hi
    handles.append(Patch(facecolor=NO_DATA, edgecolor="none"))
    names.append("no data")
    leg = ax.legend(handles, names, frameon=False, ncol=min(len(names), 4), loc="upper center",
                    bbox_to_anchor=(0.5, 0.0), fontsize=8.5, handlelength=1.2, title=p.get("y_label") or None,
                    title_fontsize=8.5, borderaxespad=0.2)
    for t in leg.get_texts():
        t.set_color(INK2)
    if leg.get_title():
        leg.get_title().set_color(INK2)
    return unmatched


def render_png(p, dpi=110):
    """Return PNG bytes for a payload dict (see module docstring)."""
    _validate(p)
    chart = p["chart"]
    if chart == "hbar":
        height = min(max(3.6, 0.28 * len(p["x"]) + 1.2), 12.0)
    elif chart == "heatmap":
        height = min(max(4.4, 0.27 * len(p["series"]) + 1.9), 28.0)
    elif chart == "map":
        height = 7.4 if p.get("region") else 5.9
    else:
        height = 3.9
    fig = Figure(figsize=(8.4, height), dpi=dpi)
    FigureCanvasAgg(fig)
    ax = fig.add_subplot(111)

    _chrome(fig, ax, p, grid_axis=None if chart in ("heatmap", "map") else ("x" if chart == "hbar" else "y"))
    unmatched = 0
    if chart == "line":
        _line(fig, ax, p)
    elif chart == "bar":
        _bar(fig, ax, p, horizontal=False)
    elif chart == "hbar":
        _bar(fig, ax, p, horizontal=True)
    elif chart == "stacked":
        _stacked(fig, ax, p)
    elif chart == "hist":
        _hist(fig, ax, p)
    elif chart == "map":
        unmatched = _map(fig, ax, p)
    else:
        _heatmap(fig, ax, p)

    # axis titles: the measure goes on the value axis, the field on the category axis
    if chart == "hbar":
        ax.set_xlabel(p.get("y_label") or "", color=INK2, fontsize=9)
    elif chart != "map":
        ax.set_xlabel(p.get("x_label") or "", color=INK2, fontsize=9)
        if chart != "heatmap":
            ax.set_ylabel(p.get("y_label") or "", color=INK2, fontsize=9)
    if unmatched:
        fig.text(0.99, 0.012, "%d place(s) could not be matched to the map" % unmatched,
                 ha="right", va="bottom", fontsize=8, color=MUTED)

    bottom = 0.09 if chart == "map" else (0.03 if (p.get("footnote") or unmatched) else 0)
    fig.tight_layout(rect=(0, bottom, 1, 0.965))
    buf = io.BytesIO()
    fig.savefig(buf, format="png", facecolor=SURFACE)
    return buf.getvalue()
