# Analytics: heatmaps, maps and sentiment

These charts are part of the [chart builder](charts.md) (**Charts** in the menu). They follow the same rules: the
browser sends a chart description, never SQL; queries are read-only; and results built from fewer than
`min_cell_size` (10) records are hidden. Pick them from "Start from a ready-made chart" or build them by hand.

The pictures below were drawn from **synthetic** data (random letters and addresses), not from real records.

## Heatmaps

Choose **Heatmap**: one field across the top (a topic code, or a date grouped by month or year), one field down the
side ("Split by"), and a count, sum or average in each cell.

* **Rows to show** goes up to 100 (for example all 99 Iowa counties). Up to 120 columns are allowed; a heatmap with
  too many months asks you to group by year instead.
* **Colour scale: each row against its own peak** shows when each topic or county surges, even if it is small next to
  the busiest rows. The numbers in the table below the chart are always the real values.
* The grey row called "Other" adds up everything beyond the row limit. It does not set the colour scale.

![Topic codes by month, each against its own peak](images/analytics-topic-heatmap.png)

## Day of the week and month of the year

"Group dates by" also offers **Day of the week** and **Month of the year** (all years together, January to December),
for bar, stacked and heatmap charts. All seven or twelve positions are always shown. Impossible dates in the data
(such as 20190230) are left out.

## Maps (US states and counties)

Choose **Map**, then "Shade by" State or County.

* **State maps:** the field must hold a state code (`IA`) or name (`Iowa`); `IA` and `Iowa` in the same data are
  combined. Alaska and Hawaii appear as insets.
* **County maps:** the county field is the main field, and **Split by** must be the state field, because county names
  repeat between states ("Washington County" exists in many states). A plain name means the county; a name ending in
  "city" means the independent city (St. Louis city and St. Louis County are different). A trailing "County" or
  "Parish" in the data is fine.
* **Zoom to one state** (county maps) draws only that state, large, with county names, and counts only that state's records.
* Places the map cannot match are counted in a note under the map instead of being dropped silently. Territories are
  not on the map. The boundaries are the US Census shapes from the [us-atlas](https://github.com/topojson/us-atlas)
  package (ISC licence), bundled in `charts-service/data`.
* Maps work with counts, sums and averages; average sentiment uses a blue-to-orange scale centred on zero.

### Choosing your state

Any state (and DC) can be drawn. In the chart builder, pick **Map**, **County**, then choose the state under
**Zoom to one state**; the map then counts only that state's records (it matches the state field holding the code
or the name, so `IA` and `Iowa` both count). Choosing County starts from your home state, and "The whole US" shows
every county.

**Home state.** The ready-made county charts follow a home state set in `.env`:

```
CHARTS_HOME_STATE=IA        # a code or a name: MO, "Missouri", "New Hampshire"; empty for none
```

(`config/charts.php`, `home_state`; the default is Iowa.) They appear when a table has the needed fields, and in the
combined list when a communications table is combined with an addresses table through `address_id`. With
`CHARTS_HOME_STATE=MO` the list reads "Missouri: map of communications by county", and so on:

| Chart | Needs |
|---|---|
| *State*: map of addresses by county | addresses (state, county) |
| *State*: map of communications by county | communications + addresses |
| *State*: heatmap of topic codes by county (up to 99 counties x top 15 topics) | communications + addresses |
| *State*: topic codes by county, each county against its own peak | communications + addresses |
| *State*: heatmap of counties by year | communications + addresses |
| *State*: map of average sentiment by county | scored communications + addresses |
| *State*: heatmap of average sentiment by county and topic | scored communications + addresses |

The heatmaps filter on the state field being the code or the name. A heatmap holds up to 100 rows, so a state with
more than 99 counties (Texas has 254, Georgia 159) shows its 99 busiest; use a filter, or the map, for the rest.
For a state other than the home state, build the heatmap by hand and add a filter on the state field.

![Iowa communications by county](images/analytics-iowa-county.png)

Data notes: a county written two ways in the data ("Polk" and "Polk County") appears as two rows in a heatmap, and a
small county's cells can be hidden when they hold fewer than 10 records. Clean county names on import if that matters.

## Sentiment

Letters are scored by a local word-list method (VADER) running in the charts service. **No text leaves your
servers, and no text is stored by the scorer:** only one number per letter, between -1 (negative) and +1 (positive),
goes into the table `sentiment_scores`.

```
docker exec -it ccdt_php php artisan migrate
docker-compose -f docker-compose.dev.yml up -d --build charts app
docker exec -it ccdt_php php artisan sentiment:score 2A1790000000        # one table, now; resumes if stopped
docker exec -it ccdt_php php artisan sentiment:score --all --queue       # every table with a text field, in the background
```

Options: `--column=Text` to choose the text field (otherwise a field called text/body/message/content, or the first
free-text field, is used), `--replace` to start over. Set `SENTIMENT_ON_IMPORT=true` to score new imports
automatically; otherwise an import marks the scores "stale" and the builder page says so.

Once a table is scored, the builder offers two extra fields on that table:

* **Sentiment score** - use it with **Average** (per year, per topic, per county, ...).
* **Sentiment label** - Positive, Neutral or Negative, for splitting and counting. A letter is Positive above +0.2 and
  Negative below -0.2 (`charts.sentiment.label_threshold`); VADER's usual 0.05 would call most polite letters positive.

Charts that use them count **scored letters only**. They can be combined with dates, topic codes and addresses like any
other field, as long as the scored table is the main one.

![Average sentiment by state](images/analytics-sentiment-state-map.png)

### How far to trust it

* It is a word list, not a reader. It misses sarcasm, irony and context, and a letter about a sad subject written
  politely can score as positive.
* Form letters and campaign mail score the same as their template, so a large mailing moves the average. Compare
  against counts before drawing conclusions.
* A letter's score is the mean of its sentence scores; very long letters are cut at 20,000 characters.
* Treat it as a way to spot where to read, not as a measurement of what constituents felt.

## Settings

In `config/charts.php`: `home_state` (`CHARTS_HOME_STATE`), `max_heatmap_rows` (100), `max_heatmap_cols` (120), `max_map_places` (4000) and
`sentiment` (`label_threshold`, `batch`, `on_import`). The charts database user needs `SELECT` on `sentiment_scores`
(already true for `GRANT SELECT ON ccdt.*`).
