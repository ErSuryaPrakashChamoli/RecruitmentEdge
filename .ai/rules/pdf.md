---
paths:
  - 'app/Services/OfferLetterRenderer.php,app/Models/OfferLetterTemplate.php,app/Filament/Resources/OfferLetterTemplates/**,app/Filament/Resources/Offers/**,resources/views/pdf/offer-letter*.blade.php'
---

# Pdf

## Offer letters render through OfferLetterRenderer
Never render an offer letter PDF straight from a Blade view — use OfferLetterRenderer::pdfViewFor($offer). Body precedence: offers.offer_letter_body (per-offer customisation) > the offer's chosen template if still active > the one made for its position (OfferLetterTemplate::for()) > defaultTemplate() > built-in pdf.offer-letter view. The salary breakup stands at the salary_breakup tag, else as an annexure (attach_breakup). Templates are Filament RichEditor HTML with merge tags (<span data-type="mergeTag" data-id="...">); add new tags to OfferLetterRenderer::MERGE_TAGS AND mergeTagValues() together. Always output via RichContentRenderer::toHtml() (sanitized), never toUnsafeHtml(). Filled merge tags keep their span wrapper, so assert on strip_tags() output in tests. Templates are managed with offer-letters.manage (CHRO, VP HR and whoever is given it; 2026-12-20, owner's decision), and only who holds it writes own wording for one offer (OfferPolicy::customizeLetter; OfferService::checkWording() enforces it). Everyone else who manages the offer (OfferPolicy::update) only chooses one of the active templates. Both only while the offer is Draft/Initiated; later through a revision.

## A picture behind the words in DomPDF
A positioned element is painted over the text unless it has z-index: -1, and position: fixed repeats it on every page. Use an <img>, not a <div>: PhpWord's HTML starts a new page before every div that follows another. Draw it opaque (a palette PNG on white): a see-through PNG costs DomPDF about half a second per letter.
