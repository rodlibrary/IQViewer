"""
Local sentiment scoring for the chart builder.

Uses the VADER lexicon (vaderSentiment, MIT licence): a rule-based scorer that runs
entirely inside this container. No text is sent anywhere, stored or logged; only the
numeric scores go back to the Laravel app.

A letter is split into sentences and each sentence gets VADER's "compound" score
(-1 most negative ... +1 most positive). The letter's score is the mean of its sentence
scores, so a long letter does not simply saturate at +1 or -1. The Laravel app labels a score
of +0.2 or more "Positive", -0.2 or less "Negative" and anything between "Neutral"
(config charts.sentiment.label_threshold). VADER's own cut-off of 0.05 is too low for polite
correspondence: words such as "please" and "thank you" alone would push most letters to positive.

This is a lexicon method: it reads wording, not context. It misses sarcasm, and
form letters (campaign mail) score by their template. Treat the results as a
rough aggregate signal, not as a judgment about any single letter.
"""
import re
from statistics import fmean
from typing import List, Optional

MAX_CHARS = 20000       # text beyond this is ignored
MAX_SENTENCES = 400

_SPLIT = re.compile(r"(?<=[.!?])\s+|\r?\n+")
_analyzer = None


_NUMBER = re.compile(r"(?<![\w.])#?\d[\d,]*(?![\w])")


def _get():
    global _analyzer
    if _analyzer is None:
        from vaderSentiment.vaderSentiment import SentimentIntensityAnalyzer
        _analyzer = SentimentIntensityAnalyzer()
    return _analyzer


def score_text(text: Optional[str]) -> Optional[float]:
    """Mean sentence compound score in [-1, 1], or None when there is nothing to score."""
    if not text or not text.strip():
        return None
    # VADER's word list holds slang numbers ("143" = I love you, "182" = I hate you), so a bill,
    # case or route number would move a letter's score: bare numbers carry no sentiment here
    text = _NUMBER.sub(" ", text)
    if not text.strip():
        return None
    sentences = [s for s in _SPLIT.split(text.strip()[:MAX_CHARS]) if s and s.strip()][:MAX_SENTENCES]
    if not sentences:
        return None
    an = _get()
    return round(fmean(an.polarity_scores(s)["compound"] for s in sentences), 4)


def score_texts(texts: List[Optional[str]]) -> List[Optional[float]]:
    return [score_text(t) for t in texts]
