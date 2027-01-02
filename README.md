# silverstripe-pdf-templates

PDF template management for Silverstripe CMS 6.1.

## Overview

This module lets editors define reusable PDF page layouts in the SiteConfig.
Each template specifies page dimensions (width × height in mm) and a set of
pages with individual margin, background and font-colour settings.

PDFs are generated server-side via **TCPDF** — no external service required. The fonts
`helvetica`, `times`, `courier`, `dejavusans` and `inter` (both Unicode) ship with the module.
Images from other servers are not loaded unless the website allows the host with the constant
`K_ALLOWED_HOSTS`.
Content blocks accept plain text or **HTML** (h1–h6, p, b, i, ul, table, …).

### Features

- Manage PDF templates in **Settings → PDF Templates**
- Each template auto-creates a **LEFT** page (hole-punch margin left) and a **RIGHT** page on first save
- Optional **COVER** page (added manually, always rendered first)
- Per-page settings: margins (T/R/B/L in mm), background PDF asset, font colour (RGB)
- Overview with a preview of every template: background, margins and placeholders for the content
- PDF preview of each page with its margins in the CMS
- Drag-and-drop page ordering
- `PdfCreator` service class for generating PDFs programmatically
- Long texts with lists and tables over as many pages as needed, with optional page numbers

---

## Developer Documentation

### Requirements

- PHP 8.5 or newer
- SilverStripe 6 (CMS 6.1; framework `^6`)
- PHP `iconv` extension
- [silverstripe-gridfield-pro](https://github.com/clesson-de/silverstripe-gridfield-pro) 2.6 or newer (installed by Composer)
- Optional: PHP extension `imagick` with Ghostscript, shows the background PDF in the overview

### Installation

```bash
composer require clesson-de/silverstripe-pdf-templates
php vendor/bin/sake dev/build flush=all
```

### Configuration

The module configuration in `_config/` is loaded automatically by SilverStripe.
After installation, run `dev/build` to apply the database changes; no separate
module configuration is required.

### Usage

### Generating a PDF

```php
use Clesson\Silverstripe\PdfTemplates\Services\PdfCreator;

$creator = PdfCreator::create('MY_TEMPLATE_UKEY');
// Plain text or HTML is accepted
$creator->addContent('<h1>Invoice</h1><p>Content for page 1 (LEFT).</p>');
$creator->addContent('<p>Content for page 2 (RIGHT).</p>');
$creator->addContent('<ul><li>Item A</li><li>Item B</li></ul>');
$creator->save('/path/to/output.pdf');
```

You can also pass a `PdfTemplate` model instance directly:

```php
$template = PdfTemplate::get()->find('Ukey', 'MY_TEMPLATE');
$creator  = PdfCreator::create($template);
```

### Long texts

`addContent()` fills exactly one page, longer content is cut off at the bottom. Use
`addFlowingContent()` for contracts, terms and other texts of any length:

```php
PdfCreator::create('CONTRACT')
    ->setTitle('Hosting agreement')   // shown by PDF viewers and next to the page numbers
    ->setFontFamily('inter')          // default: helvetica
    ->setPageNumbers(true)            // "Page 1 of 5" in the current locale
    ->addFlowingContent($contractHtml)
    ->addFlowingContent($annexHtml)   // every call starts on a new page
    ->save('/path/to/output.pdf');
```

- Every page gets the background and the margins of its LEFT or RIGHT page. Choose margins that
  keep the text clear of the logo and the footer of the letterhead; the page number is placed
  2 mm below the content area.
- Headings stay with the text below. Paragraphs, list items and table rows are only split if they
  are higher than a page. The table header (`<thead>` or a first row of `<th>`) is repeated.
- Block elements: `h1`–`h6`, `p`, `ul`, `ol` (`start`, letters with `type="a"`), `table`, `hr`,
  `blockquote`, `div`. Everything inside them is rendered by TCPDF.
- Column widths come from the first row if all cells have a `width` in percent, otherwise from
  the length of the texts. `colspan` works, `rowspan` and cell backgrounds do not.
- `inter` and `dejavusans` are embedded, so the text looks the same on every device. The other
  fonts are not embedded; PDF viewers replace them with a similar font.

### License

This module is licensed under the BSD 3-Clause License. See [LICENSE](LICENSE)
for the full license text.

### Page ordering

| Position | Page type |
|---|---|
| 1 (optional) | COVER — rendered once, no content block consumed |
| 2, 4, 6, … | LEFT — content blocks 0, 2, 4, … |
| 3, 5, 7, … | RIGHT — content blocks 1, 3, 5, … |

Flowing content uses LEFT and RIGHT alternately for as many pages as it needs, the next block
continues with the other side.

### Template variables

| Constant | Description |
|---|---|
| `PdfPageType::LEFT` | Inner page, hole-punch margin on the left |
| `PdfPageType::RIGHT` | Inner page, hole-punch margin on the right |
| `PdfPageType::COVER` | Optional cover / title page |

### Ukey generation

The `Ukey` field is auto-generated from the template `Name` on first save:

- Converted to ASCII, uppercased, spaces → underscores
- Example: `My Invoice Template` → `MY_INVOICE_TEMPLATE`
- If the key already exists a numeric suffix is appended: `MY_INVOICE_TEMPLATE_2`

### Preview in the overview

`PdfTemplatePreview::singleton()->render($template)` returns the preview as inline SVG: the cover (if there
is one) as a single page, LEFT and RIGHT as a double page. It is drawn from the current values, so nothing
has to be generated or updated.

- Dashed lines mark the margins, grey bars and areas the place for texts and images. They use the font
  colour of the page. A cover has no placeholders, because `PdfCreator` prints no content on it.
- The background is the first page of the PDF as a small image. It is created on first use and kept only
  in the cache, never as a public file. Without `imagick` and Ghostscript the preview has no background.

### SVG Preview

The `PdfSvgPreviewHelper::generate()` method renders a proportional SVG of any
page. The blue rectangle shows the content area; dashed red lines mark the
margin boundaries with mm labels.

---

## User Guide

### Creating a template

1. Go to **Settings → PDF Templates**
2. Click **Add PDF template**
3. Enter a **Name** (the unique key is auto-generated)
4. Set **Page width** and **Page height** in mm (default: A4 = 210 × 297 mm)
5. Save — two pages (LEFT and RIGHT) are created automatically

### Editing pages

1. Open the template and switch to the **Pages** tab
2. Click the edit button next to a page
3. Adjust margins, font colour or upload a background PDF
4. The PDF preview updates after saving

### Checking a template at a glance

The first column of **Settings → PDF Templates** shows every template as an open double page. Grey
placeholders that cover the logo or the footer of the letterhead mean that a margin is too small.

### Adding a cover page

1. In the **Pages** tab click **Add page**
2. Set **Page type** to **Cover page**
3. Save — the cover is automatically placed as the first page when generating PDFs

### Reordering pages

Drag and drop the rows in the Pages GridField to change the sort order.
