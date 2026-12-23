# Map boundary data

`states-albers-10m.json` and `counties-albers-10m.json` come from the npm package
[us-atlas](https://github.com/topojson/us-atlas) (version 3.x), ISC licence, copyright Michael Bostock:

> Permission to use, copy, modify, and/or distribute this software for any purpose with or without fee is
> hereby granted, provided that the above copyright notice and this permission notice appear in all copies.

They are TopoJSON simplifications of the U.S. Census Bureau cartographic boundary files (public domain),
already projected with the Albers USA projection (Alaska and Hawaii are moved below the lower 48), so the
service draws them as they are. Puerto Rico and the other territories are not included.

To update them, run `npm pack us-atlas`, unpack it and copy the two `*-albers-10m.json` files here.
