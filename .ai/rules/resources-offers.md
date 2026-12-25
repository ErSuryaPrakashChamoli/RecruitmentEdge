---
paths:
  - 'app/Services/OfferLetterIssuanceService.php,app/Jobs/ConvertOfferLetterJob.php,app/Models/OfferLetterConversion.php,app/Filament/Resources/Offers/**'
---

# Resources Offers

## Word offer letters convert on the documents queue
Phase 8.9 (P89-PERF-024). DomPDF letters are still issued inside the release transaction.

For a Word template:
- issue() fills the .docx inside the release transaction.
- It records an OfferLetterConversion (PENDING) and returns null.
- ConvertOfferLetterJob is dispatched after commit.
- completeConversion() creates the immutable OfferLetter, with issued_at = the release time.
- failConversion() marks the conversion FAILED and alerts the releaser.

Callers must handle "no letter yet": use pendingConversionFor().

Where no worker serving `documents` has been heard of lately (`WorkerHeartbeat::runnerOf()`, as MaskedResumes), the conversion runs with defer() right after the release page is sent, never in it (owner, 2026-12-25: the live server has no worker and the letter stayed "being prepared"). LibreOffice gets 60 seconds there. A failure leaves it pending until 3 tries. Pages that wait for a letter call `hurry()`, which starts a pending one after the page at most every 5 minutes; that also covers a letter released while a worker was still expected. These pages are the "Download Offer Letter" action and the candidate's offer page. The candidate's signed copy of a Word letter works the same way (`signSoon()`, `hurrySigning()`). Never call ConvertOfferLetterJob or MakeSignedOfferLetterJob dispatch directly: go through these.

Never convert in the release request. The one conversion in a request is "Download Offer Letter" for a letter not issued yet, such as a draft's: pdfFor() always returns a PDF, never the filled .docx (owner's request, 2026-12-25), and it carries the template's watermark. LibreOffice gets 25 seconds there (WordToPdfConverter::within()), then the simpler PDF is made: Cloudflare gives up at about 100.

## The candidate's signed copy is made from a copy kept at issue
Owner's request (2026-12-23). issue() and queueConversion() store, beside the letter, a "signable" copy of the same letter with marks where the candidate signs (offer_letters.signable_path, `.signable.html` for DomPDF, `.signable.docx` for Word; the conversion carries it to the OfferLetter). The letter sent has those places blank. makeSignedLetter() fills them from that copy (OfferLetterRenderer::signedPdf() / signWordLetter()), so the signed copy is the letter read, never a new render. DomPDF letters are signed right after the acceptance commits; Word letters by MakeSignedOfferLetterJob on the documents queue. A letter with no signable copy (issued before 2026-12-23) gets status `unavailable`; the acceptance still stands. Never sign from the current template or offer data.
