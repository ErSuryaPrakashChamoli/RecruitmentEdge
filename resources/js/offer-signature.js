/*
 * Accepting an offer on its page (resources/views/portal/offers/show.blade.php): the candidate opens the letter, ticks that
 * they agree to its terms, and then signs in the box that appears. The signature goes with the form as a PNG; the server
 * checks again that the letter was opened on this browser, that the box was ticked and that there is a signature in it.
 */

import { signaturePad } from './signature-pad';

const form = document.getElementById('offer-signing');

if (form) start();

function start() {
    const $ = (selector) => form.querySelector(selector);
    const consent = $('[data-consent]');
    const consentProblem = $('[data-consent-problem]');
    const signing = $('[data-signing]');
    const problem = $('[data-problem]');
    const pad = signaturePad($('[data-signature]'), { onEnd: () => { if (pad.signed()) problem.textContent = ''; } });
    let read = form.dataset.read === 'yes';

    const show = () => {
        signing.hidden = ! consent.checked;
        if (consent.checked) pad.fit();
    };

    $('[data-clear]').addEventListener('click', pad.clear);

    // The letter opens in a tab of its own; from then on the candidate may agree to it.
    document.querySelectorAll('[data-open-letter]').forEach((link) => link.addEventListener('click', () => {
        read = true;
        $('[data-read-note]').textContent = 'You have opened the letter. Read it to the end before you sign.';
        consentProblem.textContent = '';
    }));

    consent.addEventListener('change', () => {
        if (consent.checked && ! read) {
            consent.checked = false;
            consentProblem.textContent = 'Please open the offer letter and read it first.';
        }
        show();
    });

    form.addEventListener('submit', (event) => {
        if (! read) {
            event.preventDefault();
            consentProblem.textContent = 'Please open the offer letter and read it first.';
        } else if (! pad.signed()) {
            event.preventDefault();
            problem.textContent = 'Please sign in the box.';
        } else {
            $('[data-signature-value]').value = pad.dataUrl();
            $('[data-submit]').disabled = true;
        }
    });

    show();
}
