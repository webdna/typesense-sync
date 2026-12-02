# Semantic search replay, craft5 (TS-5)

Task 6.1, 2 Dec 2026. craft5's `content` collection (Harbour & Co, 37 documents), searched through a key the plugin signs, as the site's page does; top 5 of each. **Before:** word-only. **After:** `ts/all-MiniLM-L12-v2` from title, summary and keywords, weight 0.3, the plugin's tuned threshold 0.7. A number after a title is its distance: that hit came from meaning alone (no word matched).

The searches are in `replay.json`, the raw runs in `replay-before.json` and `replay-after.json`; `replay.php` reruns them.

**For Sam (TS-5 step 3):** most failed searches improved? No successful search worse? Record the verdict in task 6.1's line.

## Searches that found nothing

| Search | Before | After | Judgement |
|---|---|---|---|
| candle | *nothing* | *nothing* | |
| crockery | *nothing* | 1. The spring collection (0.66) | |
| pillowcases | *nothing* | *nothing* | |
| activities for kids | *nothing* | 1. Saturday clay club for young makers (0.62) | |
| jobs | *nothing* | 1. Fair pay at the studio (0.68) | |
| teacup | *nothing* | 1. The making of a teapot (0.51)<br>2. Meet the makers behind our autumn mugs (0.63)<br>3. Small presents for under thirty pounds (0.66)<br>4. The spring collection (0.68) | |
| dinnerware | *nothing* | 1. Hosting a dinner for twelve (0.45)<br>2. Is our stoneware dishwasher safe? (0.58)<br>3. Wedding lists at Harbour & Co (0.59)<br>4. About Harbour & Co (0.59)<br>5. The spring collection (0.59) | |
| quilt | *nothing* | 1. Introducing the linen overshirt, in three colours (0.65)<br>2. The spring collection (0.68)<br>3. Ironing linen, if you must (0.68)<br>4. Wedding lists at Harbour & Co (0.70) | |
| discount | *nothing* | 1. The seconds and samples sale (0.65)<br>2. Small presents for under thirty pounds (0.67) | |
| nautical | *nothing* | 1. About Harbour & Co (0.53)<br>2. Wedding lists at Harbour & Co (0.69) | |
| directions | *nothing* | *nothing* | |
| sustainable | *nothing* | *nothing* | |
| seaside | *nothing* | 1. About Harbour & Co (0.55)<br>2. Visiting the studio (0.58)<br>3. Our Harbour Street shop reopens (0.68) | |
| earthenware | *nothing* | 1. About Harbour & Co (0.69) | |
| jug | *nothing* | *nothing* | |
| bedspread | *nothing* | 1. The spring collection (0.67)<br>2. Choosing the right bedding size (0.68) | |
| apprenticeship | *nothing* | 1. Pottery classes for beginners (0.66) | |
| picnic | *nothing* | 1. Hosting a dinner for twelve (0.53)<br>2. How to set a table for long summer lunches (0.61)<br>3. The spring collection (0.67) | |
| cutlery | *nothing* | 1. About Harbour & Co (0.57)<br>2. The spring collection (0.63)<br>3. Why handmade costs more (0.63)<br>4. Mending chipped ceramics with kintsugi (0.67) | |
| newsletter | *nothing* | *nothing* | |

## Searches that found something

| Search | Before | After | Judgement |
|---|---|---|---|
| mugs | 1. Meet the makers behind our autumn mugs<br>2. Why handmade costs more<br>3. Small presents for under thirty pounds<br>4. Is our stoneware dishwasher safe? | 1. Meet the makers behind our autumn mugs<br>2. Why handmade costs more<br>3. Small presents for under thirty pounds<br>4. Is our stoneware dishwasher safe?<br>5. The spring collection (0.62) | |
| linen | 1. Introducing the linen overshirt, in three colours<br>2. Linen care guide<br>3. Ironing linen, if you must<br>4. How to care for stonewashed linen<br>5. Getting red wine out of a linen tablecloth | 1. Introducing the linen overshirt, in three colours<br>2. Linen care guide<br>3. Ironing linen, if you must<br>4. How to care for stonewashed linen<br>5. Where our linen comes from | |
| glaze | 1. Glaze colours explained<br>2. The story of our blue glaze<br>3. Glaze workshop dates announced<br>4. Small presents for under thirty pounds<br>5. Our new speckled pasta bowls | 1. Glaze colours explained<br>2. Glaze workshop dates announced<br>3. The story of our blue glaze<br>4. Inside the kiln: a firing day at the studio<br>5. Is our stoneware dishwasher safe? | |
| workshop | 1. Glaze workshop dates announced | 1. Glaze workshop dates announced<br>2. Studio open day (0.58)<br>3. Saturday clay club for young makers (0.67)<br>4. Pottery classes for beginners (0.69)<br>5. Our winter makers residency (0.70) | |
| overshirt | 1. Introducing the linen overshirt, in three colours | 1. Introducing the linen overshirt, in three colours | |
| kiln | 1. Inside the kiln: a firing day at the studio<br>2. Our winter makers residency | 1. Inside the kiln: a firing day at the studio<br>2. Our winter makers residency | |
| blue glaze | 1. The story of our blue glaze<br>2. Small presents for under thirty pounds<br>3. Glaze colours explained | 1. The story of our blue glaze<br>2. Glaze colours explained<br>3. Small presents for under thirty pounds<br>4. Glaze workshop dates announced (0.59)<br>5. The spring collection (0.60) | |
| Harbour Street | 1. Opening hours on Harbour Street<br>2. Our Harbour Street shop reopens<br>3. Visiting the studio | 1. Opening hours on Harbour Street<br>2. Our Harbour Street shop reopens<br>3. Visiting the studio<br>4. About Harbour & Co (0.52)<br>5. Wedding lists at Harbour & Co (0.61) | |
| open day | 1. Studio open day<br>2. Our winter makers residency<br>3. Five ways to style a small kitchen shelf<br>4. Our Harbour Street shop reopens | 1. Studio open day<br>2. Our Harbour Street shop reopens<br>3. Our winter makers residency<br>4. Five ways to style a small kitchen shelf<br>5. Opening hours on Harbour Street (0.48) | |
| spring collection | 1. The spring collection<br>2. Our Harbour Street shop reopens | 1. The spring collection<br>2. Our Harbour Street shop reopens | |
| pottery classes | 1. Pottery classes for beginners | 1. Pottery classes for beginners<br>2. Saturday clay club for young makers (0.47)<br>3. The spring collection (0.61)<br>4. Our winter makers residency (0.65)<br>5. Glaze workshop dates announced (0.66) | |
| teapot | 1. The making of a teapot | 1. The making of a teapot<br>2. Meet the makers behind our autumn mugs (0.66) | |
| kintsugi | 1. Mending chipped ceramics with kintsugi | 1. Mending chipped ceramics with kintsugi | |
| wedding list | 1. Wedding lists at Harbour & Co | 1. Wedding lists at Harbour & Co<br>2. Hosting a dinner for twelve (0.68) | |
| pasta bowls | 1. Our new speckled pasta bowls | 1. Our new speckled pasta bowls<br>2. Hosting a dinner for twelve (0.64)<br>3. Small presents for under thirty pounds (0.66)<br>4. Wedding lists at Harbour & Co (0.67) | |
| seconds sale | 1. The seconds and samples sale | 1. The seconds and samples sale<br>2. Studio open day (0.61) | |
| stonewashed linen | 1. Introducing the linen overshirt, in three colours<br>2. Linen care guide<br>3. How to care for stonewashed linen<br>4. Where our linen comes from | 1. Introducing the linen overshirt, in three colours<br>2. Linen care guide<br>3. How to care for stonewashed linen<br>4. Where our linen comes from<br>5. Ironing linen, if you must (0.43) | |
| dishwasher | 1. Is our stoneware dishwasher safe? | 1. Is our stoneware dishwasher safe?<br>2. About Harbour & Co (0.66)<br>3. Caring for wooden boards and spoons (0.67)<br>4. The spring collection (0.69) | |
| stockist | 1. Becoming a stockist | 1. Becoming a stockist | |
| tablecloth | 1. Getting red wine out of a linen tablecloth | 1. Getting red wine out of a linen tablecloth<br>2. Introducing the linen overshirt, in three colours (0.58)<br>3. How to set a table for long summer lunches (0.61)<br>4. Wedding lists at Harbour & Co (0.63)<br>5. Linen care guide (0.67) | |

## Nonsense (the threshold must keep these empty)

| Search | Before | After | Judgement |
|---|---|---|---|
| asdf qwerty | *nothing* | *nothing* | |
| zxcvbnm | *nothing* | *nothing* | |
| xkcd 927 | *nothing* | *nothing* | |
| quantum chromodynamics | *nothing* | *nothing* | |
| football fixtures | *nothing* | *nothing* | |
| car insurance quote | *nothing* | *nothing* | |
| tax return deadline | *nothing* | *nothing* | |
