"""Tests for the maps, the larger heatmaps and the local sentiment scorer."""
import os
import sys

import pytest
from fastapi.testclient import TestClient

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))
os.environ.setdefault("MPLBACKEND", "Agg")

import app as service  # noqa: E402
import geo  # noqa: E402
import render  # noqa: E402
import sentiment  # noqa: E402

PNG = b"\x89PNG\r\n\x1a\n"
client = TestClient(service.app)


# ------------------------------------------------------------------ place matching

@pytest.mark.parametrize("label,fips", [
    ("WV", "54"), ("wv", "54"), (" West Virginia ", "54"), ("W. Virginia", "54"), ("District of Columbia", "11"),
    ("DC", "11"), ("N. Carolina", "37"),
])
def test_state_labels(label, fips):
    assert geo.state_fips(label) == fips


@pytest.mark.parametrize("label", ["", "(blank)", "ZZ", "Ontario", "PR", None and ""])
def test_not_a_state(label):
    assert geo.state_fips(label) is None


@pytest.mark.parametrize("state,name,fips", [
    ("WV", "Monongalia", "54061"),
    ("WV", "MONONGALIA COUNTY", "54061"),
    ("LA", "Orleans Parish", "22071"),
    ("AK", "Anchorage Municipality", "02020"),
    ("MO", "Saint Louis", "29189"),          # the county
    ("MO", "St. Louis City", "29510"),       # the independent city
    ("MD", "Baltimore", "24005"),
    ("MD", "Baltimore City", "24510"),
    ("VA", "Fairfax City", "51600"),
    ("NV", "Carson City", "32510"),
    ("NM", "Dona Ana", "35013"),
    ("IL", "De Kalb", "17037"),              # spacing differences
    ("West Virginia", "Wood", "54107"),      # state given by name
])
def test_county_labels(state, name, fips):
    assert geo.county_fips(state, name) == fips


def test_unknown_counties_do_not_match():
    assert geo.county_fips("WV", "Nowhere") is None
    assert geo.county_fips("ZZ", "Wood") is None
    assert geo.county_fips("WV", "") is None


def test_every_county_name_finds_a_county_of_its_own_state():
    shapes = geo.shapes("county")
    for fips, name in shapes["names"].items():
        hit = geo.county_fips(geo.ABBR[fips[:2]], name)
        assert hit is not None and hit[:2] == fips[:2], (fips, name, hit)


def test_shapes_load_and_cover_the_states():
    assert len(geo.shapes("state")["paths"]) == 51
    assert len(geo.shapes("county")["paths"]) > 3100


# ------------------------------------------------------------------ maps

def state_places(skip=()):
    return [{"name": a, "value": 10 + i * 7, "n": 20} for i, a in enumerate(geo.ABBR.values()) if a not in skip]


def map_payload(**kw):
    base = {"chart": "map", "geo": "state", "title": "Records by state", "y_label": "Records",
            "agg": "sum", "places": state_places()}
    base.update(kw)
    return base


def test_state_map_renders():
    assert render.render_png(map_payload()).startswith(PNG)


def test_state_map_with_gaps_and_unmatched_places():
    places = state_places(skip=("WY", "ND")) + [{"name": "(blank)", "value": 100, "n": 100}]
    png = render.render_png(map_payload(places=places, footnote="2 cell(s) hidden"))
    assert png.startswith(PNG)


def test_state_map_diverging_sentiment_scale():
    places = [{"name": a, "value": -0.4 + 0.015 * i, "n": 30} for i, a in enumerate(geo.ABBR.values())]
    assert render.render_png(map_payload(places=places, palette="diverging", agg="mean")).startswith(PNG)


def test_county_map_renders():
    c = geo.shapes("county")["names"]
    places = [{"name": n + " County", "state": geo.ABBR[f[:2]], "value": 5 + (int(f) % 40), "n": 9}
              for f, n in c.items() if f.startswith(("54", "51", "24"))]
    assert render.render_png({"chart": "map", "geo": "county", "title": "x", "agg": "sum", "places": places}).startswith(PNG)


def test_duplicate_labels_for_one_place_are_combined(monkeypatch):
    seen = {}
    real = render.PathCollection

    class Spy(real):
        def __init__(self, paths, facecolors=None, **kw):
            if facecolors is not None and not isinstance(facecolors, str):
                seen["colors"] = list(facecolors)
            super().__init__(paths, facecolors=facecolors, **kw)

    monkeypatch.setattr(render, "PathCollection", Spy)
    # WV is listed twice (code and name): the counts add up (120), so WV lands in a higher class than TX (100)
    places = [{"name": "WV", "value": 60, "n": 60}, {"name": "West Virginia", "value": 60, "n": 60},
              {"name": "TX", "value": 100, "n": 100}, {"name": "OH", "value": 10, "n": 10},
              {"name": "PA", "value": 20, "n": 20}, {"name": "NY", "value": 30, "n": 30}]
    render.render_png(map_payload(places=places))
    ids = list(geo.shapes("state")["paths"])
    colors = seen["colors"]
    assert render.SEQ.index(colors[ids.index("54")]) > render.SEQ.index(colors[ids.index("48")])   # WV 120 > TX 100
    assert render.SEQ.index(colors[ids.index("39")]) == 0                                           # OH (10) is the lowest


def test_mean_aggregation_weights_by_record_count(monkeypatch):
    # two rows for NY: 1.0 over 1 record, 0.0 over 9 records -> mean 0.1 (not 0.5)
    places = [{"name": "NY", "value": 1.0, "n": 1}, {"name": "New York", "value": 0.0, "n": 9},
              {"name": "CA", "value": -0.5, "n": 10}, {"name": "TX", "value": 0.5, "n": 10}]
    seen = {}
    real = render._class_breaks

    def spy(values, diverging, classes=6):
        seen["values"] = sorted(round(v, 3) for v in values)
        return real(values, diverging, classes)

    monkeypatch.setattr(render, "_class_breaks", spy)
    render.render_png(map_payload(places=places, agg="mean", palette="diverging"))
    assert seen["values"] == [-0.5, 0.1, 0.5]


@pytest.mark.parametrize("bad", [
    map_payload(geo=None),
    map_payload(geo="zip"),
    map_payload(places=[]),
    map_payload(places=[{"name": "Atlantis", "value": 3}]),                                 # nothing matches
    map_payload(geo="county", places=[{"name": "Wood", "state": None, "value": 3}]),        # county without a state
])
def test_bad_maps_are_rejected(bad):
    with pytest.raises(render.RenderError):
        render.render_png(bad)


def iowa_places(other=()):
    names = geo.shapes("county")["names"]
    out = [{"name": n + " County", "state": "IA", "value": 10 + int(f) % 50, "n": 30} for f, n in names.items() if f.startswith("19")]
    return out + list(other)


def test_county_map_zoomed_to_one_state():
    p = {"chart": "map", "geo": "county", "region": "IA", "title": "Iowa", "agg": "sum", "places": iowa_places()}
    assert render.render_png(p).startswith(PNG)
    assert render.render_png(dict(p, region="Iowa")).startswith(PNG)


def test_zoomed_map_ignores_other_states():
    other = [{"name": "Cook", "state": "IL", "value": 500, "n": 500}]
    p = {"chart": "map", "geo": "county", "region": "IA", "title": "Iowa", "agg": "sum", "places": iowa_places(other)}
    assert render.render_png(p).startswith(PNG)       # would raise if nothing matched; Cook County IL is simply not drawn


@pytest.mark.parametrize("bad", [
    {"chart": "map", "geo": "state", "region": "IA", "places": [{"name": "IA", "value": 1}]},                 # states cannot be zoomed
    {"chart": "map", "geo": "county", "region": "Atlantis", "places": [{"name": "Polk", "state": "IA", "value": 1}]},
    {"chart": "map", "geo": "county", "region": "WV", "places": [{"name": "Polk", "state": "IA", "value": 1}]},   # nothing in WV
])
def test_bad_zooms_are_rejected(bad):
    with pytest.raises(render.RenderError):
        render.render_png(bad)


def test_map_endpoint_returns_png():
    r = client.post("/render", json=map_payload())
    assert r.status_code == 200 and r.content.startswith(PNG)


def test_map_endpoint_422_when_nothing_matches():
    r = client.post("/render", json=map_payload(places=[{"name": "Atlantis", "value": 3}]))
    assert r.status_code == 422


# ------------------------------------------------------------------ heatmaps

def heat(rows, cols, **kw):
    p = {"chart": "heatmap", "title": "t", "x_kind": "time", "bucket": "month",
         "x": ["%d%02d" % (2020 + c // 12, c % 12 + 1) for c in range(cols)],
         "series": [{"name": "Topic %d" % r, "values": [(r + 1) * (c % 5 + 1) for c in range(cols)]} for r in range(rows)]}
    p.update(kw)
    return p


def test_heatmap_allows_up_to_100_rows():
    assert render.render_png(heat(99, 15, bucket="year", x_kind="category")).startswith(PNG)     # the 99 Iowa counties
    assert render.render_png(heat(40, 36)).startswith(PNG)
    with pytest.raises(render.RenderError):
        render.render_png(heat(101, 12))


def test_other_charts_still_limited_to_12_series():
    p = heat(13, 6, chart="stacked")
    with pytest.raises(render.RenderError):
        render.render_png(p)


def test_heatmap_row_scale_and_diverging():
    assert render.render_png(heat(12, 24, scale="row")).startswith(PNG)
    p = heat(6, 12, palette="diverging")
    for s in p["series"]:
        s["values"] = [round((i - 5) / 10.0, 2) if i % 7 else None for i in range(12)]
    assert render.render_png(p).startswith(PNG)


def test_heatmap_row_scale_with_an_all_zero_row():
    p = heat(3, 6, scale="row")
    p["series"][1]["values"] = [0] * 6
    assert render.render_png(p).startswith(PNG)


# ------------------------------------------------------------------ sentiment

THANKS = "Thank you so much for your help with my veterans benefits. I am very grateful. Your staff was wonderful and kind."
ANGRY = "I am furious about the new tax bill. This is a terrible, disgraceful decision. You have failed us and I am disappointed."
REQUEST = "I am writing to request a copy of the report on the highway project. Please send it to my address."


def test_scores_have_the_right_sign():
    assert sentiment.score_text(THANKS) > 0.4
    assert sentiment.score_text(ANGRY) < -0.4
    assert -0.2 < sentiment.score_text(REQUEST) < 0.2      # a polite request is not "positive"


def test_empty_text_has_no_score():
    assert sentiment.score_text("") is None
    assert sentiment.score_text("   \n ") is None
    assert sentiment.score_text(None) is None


def test_scores_stay_in_range_and_long_letters_do_not_saturate():
    s = sentiment.score_text("I love this. I hate that. " * 400)
    assert -1 <= s <= 1 and abs(s) < 0.3


def test_sentiment_endpoint_scores_each_text_in_order():
    r = client.post("/sentiment", json={"texts": [THANKS, "", ANGRY, None]})
    assert r.status_code == 200
    scores = r.json()["scores"]
    assert len(scores) == 4 and scores[0] > 0 and scores[1] is None and scores[2] < 0 and scores[3] is None


def test_sentiment_endpoint_limits():
    assert client.post("/sentiment", json={"texts": ["a"] * 501}).status_code == 422
    assert client.post("/sentiment", json={}).status_code == 422


def test_sentiment_endpoint_requires_the_token_when_one_is_set(monkeypatch):
    monkeypatch.setattr(service, "TOKEN", "s3cret")
    assert client.post("/sentiment", json={"texts": ["fine"]}).status_code == 401
    assert client.post("/sentiment", json={"texts": ["fine"]}, headers={"X-Charts-Token": "s3cret"}).status_code == 200
    assert client.post("/render", json=map_payload()).status_code == 401


def test_bare_numbers_do_not_move_the_score():
    from sentiment import score_text
    base = "The meeting is on Tuesday at noon in room 4."
    for n in ("143", "182", "#143", "1,430"):
        assert score_text(base + " Ref " + n) == score_text(base)
    assert score_text("143") is None          # nothing left to score
    assert score_text("I love the 143 bus route") == score_text("I love the bus route")
    assert score_text("Version 3.14 is great") is not None
