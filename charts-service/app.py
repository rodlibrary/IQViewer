"""
CCDT chart render service.

POST /render     - JSON in (aggregated series), PNG out
POST /sentiment  - JSON in (texts), JSON out (one score per text; nothing is stored or logged)
GET  /health

Only the Laravel app container should reach this service (it is not published
to the host in docker-compose). Set CHARTS_SERVICE_TOKEN on both sides to also
require a shared secret.
"""
import hmac
import os
import threading
from typing import List, Optional, Union

from fastapi import FastAPI, Header, HTTPException, Response
from pydantic import BaseModel, Field

import render
import sentiment

TOKEN = os.environ.get("CHARTS_SERVICE_TOKEN", "")
# matplotlib uses a lot of memory per figure; cap concurrent renders
_slots = threading.BoundedSemaphore(int(os.environ.get("CHARTS_MAX_CONCURRENT", "4")))

app = FastAPI(title="CCDT chart service", docs_url=None, redoc_url=None, openapi_url=None)


class Series(BaseModel):
    name: str = Field(max_length=200)
    values: List[Optional[float]]


class Place(BaseModel):
    name: str = Field(max_length=200)
    state: Optional[str] = Field(default=None, max_length=100)
    value: float
    n: Optional[float] = None


class Chart(BaseModel):
    chart: str
    title: str = Field(default="", max_length=200)
    x_kind: str = "category"
    bucket: Optional[str] = None
    x: List[Union[str, int, float]] = []
    x_label: str = Field(default="", max_length=200)
    y_label: str = Field(default="", max_length=200)
    footnote: str = Field(default="", max_length=300)
    series: List[Series] = []
    # heatmaps and maps
    palette: str = "sequential"          # or "diverging" (sentiment)
    scale: str = "none"                  # heatmap: "row" colours each row against its own peak
    geo: Optional[str] = None            # map: "state" or "county"
    agg: str = "sum"                     # map: how rows that match the same place combine ("sum" or "mean")
    region: Optional[str] = Field(default=None, max_length=40)   # county map: zoom to this state (e.g. "IA")
    places: List[Place] = Field(default=[], max_length=render.MAX_PLACES)


class Texts(BaseModel):
    texts: List[Optional[str]] = Field(max_length=500)


@app.get("/health")
def health():
    return {"ok": True}


def _check(token):
    if TOKEN and not hmac.compare_digest(TOKEN, token or ""):
        raise HTTPException(status_code=401, detail="bad token")


@app.post("/sentiment")
def score_sentiment(body: Texts, x_charts_token: Optional[str] = Header(default=None)):
    """One score in [-1, 1] per text (null for an empty text). The text is not kept."""
    _check(x_charts_token)
    if sum(len(t or "") for t in body.texts) > 5_000_000:
        raise HTTPException(status_code=413, detail="too much text in one request")
    return {"scores": sentiment.score_texts(body.texts)}


@app.post("/render")
def render_chart(body: Chart, x_charts_token: Optional[str] = Header(default=None)):
    _check(x_charts_token)
    if not _slots.acquire(timeout=20):
        raise HTTPException(status_code=503, detail="chart service is busy")
    try:
        png = render.render_png(body.model_dump())
    except render.RenderError as e:
        raise HTTPException(status_code=422, detail=str(e))
    except (ValueError, KeyError, IndexError) as e:
        # e.g. a time label that is not YYYYMM
        raise HTTPException(status_code=422, detail="could not draw this data: %s" % e)
    finally:
        _slots.release()
    return Response(content=png, media_type="image/png")
