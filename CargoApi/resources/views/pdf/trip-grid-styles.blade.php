        .grid-title { text-align: center; border: 0.6pt solid #332d37; border-bottom: 0; font-weight: bold; padding: 2pt; }
        .trips { table-layout: fixed; font-size: 7.5pt; }
        .trips th, .trips td { border: 0.5pt solid #332d37; padding: 2pt 3pt; vertical-align: middle; overflow-wrap: break-word; }
        .trips th { background: #f3f0f4; text-align: center; }
        .trips .day-start td { border-top-width: 0.9pt; }
        /* Dompdf loses cells spanning a page break. Break only before a new date cell. */
        .trips .day-continuation { page-break-before: avoid; }
        .trips tr { page-break-inside: avoid; }
        .trips .stores { padding: 0; }
        .store-grid { table-layout: fixed; }
        .store-grid td { border-width: 0 0.5pt 0 0; text-align: center; padding: 2pt 1pt; }
        .store-grid td:last-child { border-right: 0; }
        .trips .zone-remarks { padding: 2pt 4pt; text-align: center; font-weight: bold; word-wrap: break-word; }
        .stock-transfer, .trips .store-type { background: #fff37a; }
        .trips .with-remarks td { background-color: #cffafe; }
        .trips tr td.trip-date { background-color: white; vertical-align: middle; text-align: center; white-space: nowrap; }
        .trips .store-type { font-weight: bold; text-align: center; }
        .center { text-align: center; }
        .number { text-align: right; white-space: nowrap; }
        .rate-total { background: #60385d; color: #fff; font-weight: bold; }
        .trips .rate-total .number { background: #fff37a; color: #18151a; }
