<!-- markdownlint-disable MD041 -->
<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="https://www.yiiframework.com/image/design/logo/yii3_full_for_dark.svg">
        <source media="(prefers-color-scheme: light)" srcset="https://www.yiiframework.com/image/design/logo/yii3_full_for_light.svg">
        <img src="https://www.yiiframework.com/image/design/logo/yii3_full_for_light.svg" alt="Yii Framework" width="80%">
    </picture>
    <h1 align="center">CSV Export</h1>
    <br>
</p>
<!-- markdownlint-enable MD041 -->

<p align="center">
    <a href="https://github.com/yii2-extensions/csv-export/actions/workflows/build.yml" target="_blank">
        <img src="https://img.shields.io/github/actions/workflow/status/yii2-extensions/csv-export/build.yml?style=for-the-badge&label=PHPUnit&logo=github" alt="PHPUnit">
    </a>
    <a href="https://codecov.io/github/yii2-extensions/csv-export" target="_blank">
        <img src="https://img.shields.io/codecov/c/github/yii2-extensions/csv-export.svg?style=for-the-badge&logo=codecov&logoColor=white&label=Coverage" alt="Coverage">
    </a>
    <a href="https://dashboard.stryker-mutator.io/reports/github.com/yii2-extensions/csv-export/main" target="_blank">
        <img src="https://img.shields.io/endpoint?style=for-the-badge&url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fyii2-extensions%2Fcsv-export%2Fmain" alt="Mutation Testing">
    </a>
    <a href="https://github.com/yii2-extensions/csv-export/actions/workflows/static.yml" target="_blank">
        <img src="https://img.shields.io/github/actions/workflow/status/yii2-extensions/csv-export/static.yml?style=for-the-badge&label=PHPStan&logo=github" alt="PHPStan">
    </a>
</p>

<p align="center">
    <strong>CSV data export for Yii2 data providers and queries</strong><br>
    <em>Batched reads, file splitting, ZIP archiving, spreadsheet-safe text, and download delivery</em>
</p>

Export a data provider or a query to CSV through a grid-style column configuration. The exporter reads one batch at a
time, can split the result into several files, and delivers it as a saved file or a browser download.

## Features

<picture>
    <source media="(min-width: 768px)" srcset="https://raw.githubusercontent.com/yii2-extensions/csv-export/main/docs/svgs/features.svg">
    <img src="https://raw.githubusercontent.com/yii2-extensions/csv-export/main/docs/svgs/features-mobile.svg" alt="Feature Overview" style="width: 100%;">
</picture>

## Quick start

### Installation

Requires PHP 8.3 or later. The built-in archiver needs the `zip` extension when an export produces several files.

```bash
composer require yii2-extensions/csv-export:1.0.x-dev
```

For development installs, follow the
[installation guide](https://github.com/yii2-extensions/csv-export/blob/main/docs/installation.md).

### Usage

A sales schema: `order` has a `number`, a `status`, a `total` and a `created_at` timestamp, and references `customer`
(`name`, `email`) through a `customer_id` foreign key. `Order` declares the `customer` relation.

```php
use yii2\extensions\csvexport\CsvExporter;
use yii2\extensions\csvexport\SerialColumn;

$exporter = new CsvExporter(
    [
        // Read 500 orders at a time. with() loads the customers of each batch in one query.
        'query' => Order::find()
            ->with('customer')
            ->where(['status' => 'paid'])
            ->orderBy(['id' => SORT_ASC]),
        'batchSize' => 500,
        'columns' => [
            // A row number that keeps counting across batches and files.
            ['class' => SerialColumn::class],
            // Shorthand: attribute, attribute:format or attribute:format:label.
            // Without a label, the header is the attribute label of the model.
            'number',
            'created_at:datetime:Placed at',
            // A value read through the relation.
            ['attribute' => 'customer.name', 'header' => 'Customer'],
            // A computed value.
            [
                'header' => 'Contact',
                'value' => static fn(Order $order): string => strtolower($order->customer->email),
            ],
            // A formatter format with arguments, and a footer cell.
            ['attribute' => 'total', 'format' => ['decimal', 2], 'footer' => 'Paid orders only'],
        ],
        'showFooter' => true,
        // The limit counts the header and the footer: each file holds up to 49,998 orders and repeats both rows.
        'maxEntriesPerFile' => 50000,
        'csvFileConfig' => [
            'cellDelimiter' => ';',
            // A byte order mark for spreadsheet import.
            'writeBom' => true,
            // An apostrophe before text that a spreadsheet would run as a formula, such as =HYPERLINK(...).
            'spreadsheetSafe' => true,
        ],
        // Files are named orders-001.csv, orders-002.csv; several files are delivered as orders.zip.
        'resultConfig' => ['fileBaseName' => 'orders'],
    ],
);
```

`export()` returns an `ExportResult` that owns the temporary files until they are delivered:

```php
use yii2\extensions\csvexport\ExportResult;

// In a controller action: a download. One file is offered as orders.csv,
// a split export as orders.csv.zip. The temporary files are removed after the response is sent.
return $exporter->export()->send('orders.csv');

// In a console command: publish to a path. A failed delivery returns false
// and leaves the result in place, so it can be saved somewhere else.
$result = $exporter->export();

// Archive even when the orders fit in one file, so the destination is always a ZIP.
$result->forceArchive = true;

if (!$result->saveAs('/reports/orders.zip')) {
    $result->saveAs('/backup/orders.zip');
}

// In a maintenance task: remove the workspaces that interrupted exports left behind more than a day ago.
ExportResult::purgeExpired('@runtime/csv-export', 86400);
```

Data providers, custom archivers and tab-separated output are in the
[Usage Examples](https://github.com/yii2-extensions/csv-export/blob/main/docs/examples.md). The
[Configuration Guide](https://github.com/yii2-extensions/csv-export/blob/main/docs/configuration.md) details every
option, the CSV dialect and the cleanup of temporary files.

## Documentation

Practical guides and complete examples for batched exports, CSV output and delivery.

- 📚 [Installation Guide](https://github.com/yii2-extensions/csv-export/blob/main/docs/installation.md): requirements,
  development installation and the runtime directory.
- ⚙️ [Configuration Guide](https://github.com/yii2-extensions/csv-export/blob/main/docs/configuration.md): data sources,
  columns, splitting, CSV dialect and temporary files.
- 💡 [Usage Examples](https://github.com/yii2-extensions/csv-export/blob/main/docs/examples.md): providers, queries,
  downloads, archives and cleanup.
- 🧪 [Testing Guide](https://github.com/yii2-extensions/csv-export/blob/main/docs/testing.md): development checks.

The guides and the [API reference](https://yii2-framework.github.io/docs/extensions/csv-export/reference/) generated
from the PHPDoc in `src/` are published at <https://yii2-framework.github.io/docs/extensions/csv-export/>.

## AI assistance

AI agents: read the [documentation index](https://yii2-framework.github.io/docs/llms.txt) and fetch the Markdown version
of a page by appending `index.md` to its URL. The
[AI agents guide](https://yii2-framework.github.io/docs/project/ai-agents/) covers skill installation, client setup and
verification.

- 🤖 [`yii2-csv-export` skill](https://github.com/yii2-extensions/csv-export/blob/main/docs/agents.md): batched CSV
  export from data providers and queries, CSV dialect and spreadsheet policy, archiving, delivery and workspace cleanup.
- 🧭 [`yii2-framework` skill](https://yii2-framework.github.io/docs/guide/skills/yii2-framework/): Yii 22.0 application
  conventions.

The hosted documentation covers Yii 22.0. If it does not match the installed revision or is unavailable, use the
[repository guides](#documentation), the [skill source](skills/yii2-csv-export/SKILL.md), the source PHPDoc and the
[changelog](CHANGELOG.md).

## Package information

[![PHP](https://img.shields.io/badge/%3E%3D8.3-777BB4.svg?style=for-the-badge&logo=php&logoColor=white)](https://www.php.net/releases/8.3/en.php)
[![Yii 2.0.55+](https://img.shields.io/badge/%3E%3D2.0.55-0073AA.svg?style=for-the-badge&logo=yii&logoColor=white)](https://github.com/yiisoft/yii2/releases/tag/2.0.55)
[![Yii 22.0.x](https://img.shields.io/badge/22.0.x-0073AA.svg?style=for-the-badge&logo=yii&logoColor=white)](https://github.com/yiisoft/yii2/tree/22.0)

## Project status

[![PHPStan Level Max](https://img.shields.io/badge/PHPStan-Level%20Max-4F5D95.svg?style=for-the-badge&logo=github&logoColor=white)](https://github.com/yii2-extensions/csv-export/actions/workflows/static.yml)
[![Quality](https://img.shields.io/github/actions/workflow/status/yii2-extensions/csv-export/quality.yml?style=for-the-badge&label=Quality&logo=github)](https://github.com/yii2-extensions/csv-export/actions/workflows/quality.yml)
[![StyleCI](https://img.shields.io/badge/dynamic/xml?url=https%3A%2F%2Fgithub.styleci.io%2Frepos%2F1474792240%2Fshield%3Fbranch%3Dmain&query=%2F%2F*%5Blocal-name%28%29%3D%27text%27%5D%5B2%5D&label=StyleCI&style=for-the-badge&logo=github&logoColor=white&color=4F5D95)](https://github.styleci.io/repos/1474792240?branch=main)

## Security

[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/yii2-extensions/csv-export/badge?style=for-the-badge)](https://scorecard.dev/viewer/?uri=github.com/yii2-extensions/csv-export)
[![Zizmor](https://img.shields.io/github/actions/workflow/status/yii2-extensions/csv-export/security.yml?style=for-the-badge&label=Zizmor&logo=github)](https://github.com/yii2-extensions/csv-export/actions/workflows/security.yml)

## Built with AI

[![Built with Claude Code](https://img.shields.io/badge/Built%20with-Claude%20Code-D97757.svg?style=for-the-badge&logo=claude&logoColor=white)](https://claude.com/claude-code)
[![Built with Codex](https://img.shields.io/badge/Built%20with-Codex-10A37F.svg?style=for-the-badge&logo=openaigym&logoColor=white)](https://openai.com/codex)
[![Reviewed by CodeRabbit](https://img.shields.io/badge/Reviewed%20by-CodeRabbit-FF570A.svg?style=for-the-badge&logo=coderabbit&logoColor=white)](https://www.coderabbit.ai)

## Our social networks

[![Follow on X](https://img.shields.io/badge/-Follow%20on%20X-1DA1F2.svg?style=for-the-badge&logo=x&logoColor=white&labelColor=000000)](https://x.com/Terabytesoftw)
[![Follow on Facebook](https://img.shields.io/badge/-Follow%20on%20Facebook-1877F2.svg?style=for-the-badge&logo=facebook&logoColor=white&labelColor=000000)](https://www.facebook.com/wilmer.arambula.9)
[![Join our Subreddit](https://img.shields.io/badge/-Join%20our%20Subreddit-FF4500.svg?style=for-the-badge&logo=reddit&logoColor=white&labelColor=000000)](https://www.reddit.com/r/Yii2/)
[![Join on Telegram](https://img.shields.io/badge/-Join%20on%20Telegram-26A5E4.svg?style=for-the-badge&logo=telegram&logoColor=white&labelColor=000000)](https://t.me/yii_framework_in_english)

## Credits

Inspired by [`yii2tech/csv-grid`](https://github.com/yii2tech/csv-grid) by Paul Klimov.

## License

[![License](https://img.shields.io/badge/License-BSD--3--Clause-brightgreen.svg?style=for-the-badge&logo=opensourceinitiative&logoColor=white&labelColor=555555)](LICENSE)
