# Third-party files served locally

So HomeIO's icons and charts work without the internet (and without CDN requests). Each file is byte-for-byte the
published release; the pages keep their `integrity` hashes, so a changed file is refused by the browser.

| Files | Version | Source | License |
|---|---|---|---|
| `fontawesome/css/all.min.css`, `fontawesome/webfonts/*` | Font Awesome Free 6.5.1 | cdnjs (CSS matches the page's SRI hash; fonts identical to the npm package `@fortawesome/fontawesome-free@6.5.1`) | Icons CC BY 4.0, fonts SIL OFL 1.1, code MIT |
| `chartjs/chart.min.js` | Chart.js 3.7.1 | cdnjs (matches the page's SRI hash) | MIT |
| `chartjs/chartjs-adapter-date-fns.bundle.min.js` | chartjs-adapter-date-fns 3.0.0 | jsDelivr (matches the page's SRI hash) | MIT |

To update one, download the new release, put its SRI hash in the page(s) that load it, and replace the file here.
