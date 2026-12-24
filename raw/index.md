# 

> 

<u-page-hero>
<template v-slot:title="">

Data Lens

</template>

<template v-slot:description="">

Custom reporting for Laravel Filament panels.

Administrators build dynamic custom reports — columns from any model or relationship, advanced filters, aggregate columns, calculated fields — and export to CSV/XLSX or schedule them by email.

</template>

<template v-slot:links="">
<u-button color="neutral" size="xl" to="/getting-started/installation" trailing-icon="i-lucide-arrow-right">

Get started

</u-button>
</template>

<u-color-mode-image :height="980" :width="1440" alt="A Data Lens report in a Filament panel, with a monthly revenue chart, an orders by status chart and a table of orders" className="w-full,rounded-xl,shadow-2xl,ring,ring-default" dark="/images/report-dark.webp" light="/images/report-light.webp">



</u-color-mode-image>
</u-page-hero>

<u-page-section>
<template v-slot:title="">

Why choose Data Lens?

</template>

<template v-slot:features="">
<u-page-feature icon="i-lucide-table-2">
<template v-slot:title="">

Visual Report Builder

</template>

<template v-slot:description="">

Build reports from any model or relationship with columns, filters, and aggregates — no code required.

</template>
</u-page-feature>

<u-page-feature icon="i-lucide-building">
<template v-slot:title="">

Multi-Tenant Ready

</template>

<template v-slot:description="">

Automatic data isolation, tenant-scoped caching, and tenant-shared reports for SaaS applications.

</template>
</u-page-feature>

<u-page-feature icon="i-lucide-sigma">
<template v-slot:title="">

Calculated & Aggregate Columns

</template>

<template v-slot:description="">

COUNT, SUM, AVG, date arithmetic, and simple math between columns — defined entirely through the UI.

</template>
</u-page-feature>

<u-page-feature icon="i-lucide-download">
<template v-slot:title="">

CSV & XLSX Exports

</template>

<template v-slot:description="">

Streaming exports for large datasets, queued processing, and configurable formats.

</template>
</u-page-feature>

<u-page-feature icon="i-lucide-clock">
<template v-slot:title="">

Scheduled Reports

</template>

<template v-slot:description="">

RFC 5545 recurrence rules for daily, weekly, or monthly report delivery by email.

</template>
</u-page-feature>

<u-page-feature icon="i-lucide-puzzle">
<template v-slot:title="">

Full Filament Integration

</template>

<template v-slot:description="">

Works with Filament panels, multi-panel setups, and the Custom Dashboards plugin.

</template>
</u-page-feature>
</template>
</u-page-section>
