/*
 * The information sheet a candidate fills in on their phone (resources/views/portal/form): one step at a time, questions
 * that depend on an answer, rows to add, months counted from the dates, a photo from the phone's own camera and a
 * signature drawn with a finger. What is written stays on this phone until it is sent, so a lost connection or a closed
 * tab costs nothing. The server checks everything again (SubmitInformationSheetRequest).
 *
 * A form the recruiter sent back has only the parts to change, filled in as the candidate sent them, and the signature.
 */

import { nameCase } from './name-case';

const form = document.getElementById('information-form');

if (form) start();

function start() {
    const $ = (selector, within = form) => within.querySelector(selector);
    const $$ = (selector, within = form) => [...within.querySelectorAll(selector)];

    const steps = $$('[data-step]');
    const nextButton = $('[data-next]');
    const backButton = $('[data-back]');
    const problem = $('[data-problem]');
    const states = JSON.parse($('[data-states]').textContent);
    const [thisYear, thisMonth] = form.dataset.month.split('-').map(Number);
    let current = steps[0];
    let photo = null;
    const resume = () => $('[data-resume]')?.files[0] ?? null;

    /* Answers */

    const value = (name) => {
        const controls = $$(`[name="${CSS.escape(name)}"]`);
        const control = ['radio', 'checkbox'].includes(controls[0]?.type) ? controls.find((each) => each.checked) : controls[0];

        return control?.value.trim() ?? '';
    };
    const shown = (element) => element.closest('fieldset[data-show]:disabled') === null;

    // data-show="name=a|b" or "name!=a": what does not apply is hidden, and disabled so it is neither asked nor sent.
    function applyConditions() {
        $$('[data-show]').forEach((element) => {
            const [, name, operator, wanted] = element.dataset.show.match(/^(.+?)(!=|=)(.*)$/);
            const applies = wanted.split('|').includes(value(name)) === (operator === '=');
            element.disabled = !applies;
            if (!element.hasAttribute('data-step')) element.hidden = !applies;
        });
    }

    /* Rows */

    function addRow(repeat, index = null) {
        const rows = $('[data-rows]', repeat);
        const used = $$('[data-row]', rows).map((row) => Number(row.dataset.row));
        const number = index ?? Math.max(-1, ...used) + 1;
        const holder = document.createElement('div');
        holder.innerHTML = $('template', repeat).innerHTML.replaceAll('__i__', String(number));
        const row = holder.firstElementChild;
        row.dataset.row = String(number);
        rows.append(row);
        numberRows(repeat);

        return row;
    }

    function numberRows(repeat) {
        const rows = $$('[data-row]', repeat);
        rows.forEach((row, index) => {
            const title = $('[data-row-title]', row);
            title.textContent = repeat.dataset.max === '1' || repeat.dataset.min === '0' ? title.dataset.text : `${title.dataset.text} ${index + 1}`;
            $('[data-remove]', row).hidden = rows.length <= Number(repeat.dataset.min);
        });
        $('[data-add]', repeat).hidden = rows.length >= Number(repeat.dataset.max);
    }

    /* Months worked: both the first and the last month count, as on the server (InformationSheetFields::months). */

    const monthIndex = (name) => {
        const [month, year] = [Number(value(`${name}[m]`)), Number(value(`${name}[y]`))];

        return month && year ? year * 12 + month : null;
    };
    const currentIndex = thisYear * 12 + thisMonth;

    function countMonths() {
        $$('[data-repeat="jobs"] [data-row]').forEach((row) => {
            const name = `jobs[${row.dataset.row}]`;
            const from = monthIndex(`${name}[from]`);
            const to = value(`${name}[current]`) === '1' ? currentIndex : monthIndex(`${name}[to]`);
            const output = $('[data-months]', row);
            const months = from !== null && to !== null ? to - from + 1 : 0;
            output.hidden = months < 1 || to > currentIndex;
            output.textContent = `You worked here for ${monthsLabel(months)}`;
        });
    }

    function monthsLabel(months) {
        const unit = (count, name) => `${count} ${name}${count === 1 ? '' : 's'}`;
        const [years, rest] = [Math.floor(months / 12), months % 12];

        return unit(months, 'month') + (years === 0 ? '' : ` (${unit(years, 'year')}${rest ? ` ${unit(rest, 'month')}` : ''})`);
    }

    /* Checks: each returns what is wrong, or nothing */

    /* Numbers of the client's own country, however they are written; one from abroad with its country code (PhoneNumber) */
    const home = JSON.parse(form.dataset.mobile);
    const bareMobile = (text) => {
        const number = text.replace(/[^\d+]/g, '').replace(/^00/, '+');

        return (home && number.match(new RegExp(`^(?:\\+?${home.code}0?|0)?(${home.pattern})$`))?.[1]) || number;
    };
    const isMobile = (text) => {
        const number = bareMobile(text);

        return number.startsWith('+') ? /^\+\d{8,15}$/.test(number) && !(home && number.startsWith(`+${home.code}`)) : Boolean(home) && new RegExp(`^${home.pattern}$`).test(number);
    };
    // An Indian client's numbers have ten digits (PhoneNumber::formRule): the box takes no more, and a 0 or +91 in front goes.
    // A number that starts with + or 00 is from abroad. Returns what to say when something was not taken.
    const holdMobile = (control, before) => {
        const number = bareMobile(control.value);
        if (!home?.digits || number.startsWith('+')) return '';
        const digits = number.replace(/\D/g, '');
        if (digits.length <= home.digits) {
            if (control.value !== digits) control.value = digits;

            return '';
        }
        // Too long from an earlier visit: it can still be made shorter.
        if (control.value.length > before.length) control.value = before;

        return `Only ${home.digits} digits, without ${home.code} in front.`;
    };
    const amount = (text) => Number(text.replace(/[,\s]/g, ''));
    const [leastPay, mostPay] = form.dataset.pay.split('-').map(Number);
    const checks = {
        mobile: (text) => (isMobile(text) ? '' : form.dataset.mobileMessage),
        // The candidate's own: verified by the code texted to it.
        'own-mobile': (text) => (!isMobile(text) ? form.dataset.mobileMessage : mobileCode.isDone() ? '' : mobileCode.message),
        'other-mobile': (text) => (!isMobile(text) ? form.dataset.mobileMessage : bareMobile(text) === bareMobile(value('mobile')) ? 'Enter a number other than your own, or leave this empty.' : ''),
        email: (text) => (/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(text) ? '' : 'Enter a valid email address, like name@example.com.'),
        pay: (text) => (amount(text) >= leastPay && amount(text) <= mostPay ? '' : form.dataset.payMessage),
        marks: (text) => {
            const marks = Number(text.replace(/%|cgpa/gi, ''));

            return marks >= 1 && marks <= 100 ? '' : 'Enter your percentage or CGPA, for example 72 or 7.8.';
        },
        pin: (text) => (/^[1-9]\d{5}$/.test(text) ? '' : 'The PIN code has 6 digits.'),
        aadhaar: (text) => (/^[2-9]\d{11}$/.test(text.replace(/\s/g, '')) ? '' : 'Enter the 12 digits of your Aadhaar card.'),
        postal: (text) => (/^[A-Za-z0-9 -]{2,16}$/.test(text) ? '' : 'Please check the postal code.'),
        any: () => '',
        address: (text) => (text.length >= 5 ? '' : 'Please write the full address.'),
        date: () => {
            const [day, month, year] = ['d', 'm', 'y'].map((part) => Number(value(`dob[${part}]`)));

            return new Date(year, month - 1, day).getDate() === day ? '' : 'Please check your date of birth.';
        },
        past: (_, field) => (monthIndex(nameOf(field)) > currentIndex ? 'This month has not come yet.' : ''),
        'after-start': (_, field) => {
            const end = monthIndex(nameOf(field));
            const begin = monthIndex(nameOf(field).replace('[to]', '[from]'));

            return end > currentIndex ? 'This month has not come yet.' : begin !== null && end < begin ? 'The end cannot be before the start.' : '';
        },
    };
    /* The code texted to the mobile number (MobileVerification). What it proves is kept with the draft, for that number only. */

    const mobileCode = (() => {
        const box = $('[data-mobile-code]');
        if (!box) return { isDone: () => true, follow: () => {}, forget: () => {} };
        const [proof, sendButton, codeBox, code, checkButton, status] = ['[name="mobile_proof"]', '[data-send-code]', '[data-code-box]', '[data-code]', '[data-check-code]', '[data-code-status]'].map((selector) => $(selector, box));
        const number = () => bareMobile(value('mobile'));
        const field = () => $('[data-field="mobile"]');
        let provenNumber = null;
        let sentTo = null;
        let waiting = null;

        const isDone = () => (proof.value !== '' && provenNumber === number()) || (box.dataset.verified !== '' && bareMobile(box.dataset.verified) === number());
        const tell = (text, state = null) => {
            status.textContent = text;
            status.toggleAttribute('data-done', state === 'done');
            status.toggleAttribute('data-wrong', state === 'wrong');
        };
        const prove = (note, text, state) => {
            proof.value = note;
            provenNumber = number();
            sentTo = null;
            draw();
            tell(text, state);
            say(field(), '');
            saveDraft();
        };
        // What belongs to the number as it is now: nothing to do, a code to type, or a code to ask for.
        const draw = () => {
            codeBox.hidden = isDone() || sentTo !== number();
            sendButton.hidden = isDone() || !isMobile(value('mobile'));
            if (waiting === null) sendButton.textContent = codeBox.hidden ? 'Send code' : 'Send a new code';
        };
        const follow = () => {
            if (proof.value !== '' && provenNumber === null) provenNumber = number();
            if (provenNumber !== null && provenNumber !== number()) {
                proof.value = '';
                provenNumber = null;
            }
            draw();
            tell(isDone() ? 'This number is verified.' : codeBox.hidden ? '' : status.textContent, isDone() ? 'done' : null);
        };
        // A new code can be asked for after half a minute; most messages are there by then.
        const pause = (seconds) => {
            clearTimeout(waiting);
            waiting = seconds > 0 ? setTimeout(() => pause(seconds - 1), 1000) : null;
            sendButton.disabled = seconds > 0;
            if (seconds > 0) sendButton.textContent = `Send a new code (${seconds})`; else draw();
        };
        const ask = async (url, answers) => {
            const data = new FormData();
            data.set('mobile', value('mobile'));
            Object.entries(answers).forEach(([name, answer]) => data.set(name, answer));
            const response = await post(url, data);

            return { ok: response.ok, status: response.status, ...(await response.json().catch(() => ({}))) };
        };
        const failed = (answer) => tell(answer.errors ? Object.values(answer.errors)[0][0] : (answer.status === 429 && !/code/i.test(answer.message ?? '') ? 'Please wait a minute and try again.' : answer.message) || 'This did not work. Please try again.', 'wrong');

        sendButton.addEventListener('click', async () => {
            const to = number();
            sendButton.disabled = true;
            tell('Sending the code…');
            try {
                const answer = await ask(box.dataset.send, {});
                if (to !== number()) { sendButton.disabled = false; follow(); return; }
                if (!answer.ok) { sendButton.disabled = false; failed(answer); return; }
                if (!answer.sent) {
                    sendButton.disabled = false;
                    prove(answer.proof, 'We cannot text this number just now. If it is right, carry on: your recruiter will check it with you.', null);

                    return;
                }
                sentTo = to;
                code.value = '';
                draw();
                pause(30);
                tell('We sent a code by text message. It works for 10 minutes.');
                say(field(), '');
                code.focus();
            } catch {
                sendButton.disabled = false;
                tell('No connection. Please try again.', 'wrong');
            }
        });
        const check = async () => {
            if (checkButton.disabled) return;
            if (!/^\d{6}$/.test(code.value)) { tell('Enter the 6 digits from the text message.', 'wrong'); return; }
            checkButton.disabled = true;
            try {
                const answer = await ask(box.dataset.check, { code: code.value });
                if (answer.ok) { clearTimeout(waiting); waiting = null; sendButton.disabled = false; prove(answer.proof, 'This number is verified.', 'done'); } else failed(answer);
            } catch {
                tell('No connection. Please try again.', 'wrong');
            } finally {
                checkButton.disabled = false;
            }
        };
        checkButton.addEventListener('click', check);
        code.addEventListener('input', () => {
            code.value = code.value.replace(/\D/g, '').slice(0, 6);
            if (code.value.length === 6) check();
        });
        code.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') { event.preventDefault(); check(); }
        });

        return { isDone, follow, message: box.dataset.message, forget: () => { proof.value = ''; box.dataset.verified = ''; follow(); } };
    })();

    const nameOf = (field) => $('[name]', field).name.replace(/\[[my]\]$/, '');

    function whatIsWrong(field) {
        if (field.dataset.field === 'photo') return photo ? '' : 'Please take your photo.';
        if (field.dataset.field === 'signature') return signature.signed() ? '' : 'Please sign in the box.';
        if (field.dataset.field === 'resume') return whatIsWrongWithResume(resume());

        const controls = $$('[name]', field);
        if (controls[0].type === 'radio') return controls.some((control) => control.checked) ? '' : 'Please choose one.';
        if (controls[0].type === 'checkbox') return controls[0].checked ? '' : 'Please tick this box to send the form.';

        // Somebody who is still studying has no marks yet.
        const studying = field.dataset.check === 'marks' && Number(value(controls[0].name.replace('[marks]', '[year]'))) > thisYear;
        const empty = controls.some((control) => control.value.trim() === '');
        if (empty) return 'required' in field.dataset && !studying ? (controls[0].tagName === 'SELECT' ? 'Please choose.' : 'Please fill this in.') : '';
        if (controls[0].type === 'text' && controls[0].value.trim().length < 2 && !field.dataset.check) return 'This looks too short.';

        return checks[field.dataset.check]?.(controls[0].value.trim(), field) ?? '';
    }

    function whatIsWrongWithResume(file) {
        if (!file) return 'Please add your resume.';
        // Some phones leave the ending off the name, but say what kind of file it is.
        if (!/\.(pdf|docx?)$/i.test(file.name) && !/^application\/(pdf|msword|vnd\.openxmlformats-officedocument\.wordprocessingml\.document)$/.test(file.type)) return 'Choose a PDF or Word file of up to 5 MB.';

        return file.size > 5 * 1024 * 1024 ? 'This file is larger than 5 MB. Choose a smaller one.' : '';
    }

    function say(field, message) {
        $('[data-error]', field).textContent = message;
        $$('[name]', field).forEach((control) => control.setAttribute('aria-invalid', message ? 'true' : 'false'));
    }

    function checkStep(step) {
        const wrong = $$('[data-field]', step).filter((field) => shown(field)).filter((field) => {
            const message = whatIsWrong(field);
            say(field, message);

            return message !== '';
        });
        wrong[0]?.scrollIntoView({ block: 'center', behavior: 'smooth' });
        $('input, select, button, canvas', wrong[0] ?? document.createElement('div'))?.focus({ preventScroll: true });

        return wrong.length === 0;
    }

    /* Steps: the phone's Back button goes to the step before, not away from the form */

    const path = () => steps.filter((step) => !step.disabled);

    function show(step, { remember = true, focus = true } = {}) {
        applyConditions();
        const all = path();
        current = all.includes(step) ? step : all[0];
        const position = all.indexOf(current);
        steps.forEach((each) => { each.hidden = each !== current; });
        $('[data-position]').textContent = `Step ${position + 1} of ${all.length}`;
        $('[data-bar]').style.width = `${((position + 1) / all.length) * 100}%`;
        backButton.hidden = position === 0;
        nextButton.textContent = position === all.length - 1 ? nextButton.dataset.send : 'Next';
        problem.textContent = '';

        if (remember) history.pushState({ step: steps.indexOf(current) }, '');
        if (position === all.length - 1) { signature.fit(); review(); } else camera.stop();
        if ($('[data-repeat="references"]', current)) suggestCompany();
        if (focus) {
            window.scrollTo({ top: 0 });
            $('[data-heading]', current).focus({ preventScroll: true });
        }
        saveDraft();
    }

    window.addEventListener('popstate', (event) => show(steps[event.state?.step ?? 0], { remember: false }));
    backButton.addEventListener('click', () => history.back());

    // The people to ask are from the last company, so its name is already there.
    function suggestCompany() {
        const company = $('[name^="references["][name$="[company]"]', current);
        const last = $('[name^="jobs["][name$="[company]"]');
        if (company && last && company.value === '') company.value = last.value;
    }

    /* The answers read back before signing */

    function review() {
        const target = $('[data-review]');
        const copy = (name) => $(`[data-review-${name}]`).content.firstElementChild.cloneNode(true);
        target.replaceChildren(...path().slice(0, -1).map((step) => {
            const section = copy('step');
            const list = $('dl', section);
            let group = null;
            $('h2', section).textContent = $('[data-heading]', step).textContent;
            $('button', section).addEventListener('click', () => show(step));
            $$('[data-field], [data-tick]', step).filter((field) => shown(field)).forEach((field) => {
                const answer = answerOf(field);
                if (!answer) return;
                const own = field.closest('[data-row], [data-group], [data-address], [data-relative]');
                const line = copy('answer');
                if (own && own !== group) {
                    const title = copy('group');
                    title.textContent = $('h2, h3', own).textContent;
                    list.append(title);
                }
                if (!own && group) line.classList.add('mt-2');
                group = own;
                $('dt', line).textContent = $('[data-label]', field).firstChild.textContent;
                $('dd', line).textContent = answer;
                list.append(line);
            });

            return section;
        }));
    }

    function answerOf(field) {
        const controls = $$('[name]', field);
        if (controls[0].type === 'radio') return controls.find((control) => control.checked)?.closest('label').textContent.trim() ?? '';
        if (controls[0].type === 'checkbox') return controls[0].checked ? 'Yes' : '';

        return controls.map((control) => (control.tagName === 'SELECT' && control.value ? control.selectedOptions[0].textContent : control.value.trim())).join(' ').trim();
    }

    /* Photo: the camera inside the page where the browser allows it, else the phone's own camera app */

    const camera = (() => {
        const box = $('[data-photo]');
        if (!box) return { stop: () => {} };
        const [frame, video, image, open, shoot, pick] = ['[data-frame]', 'video', 'img', '[data-camera]', '[data-shoot]', '[data-pick]'].map((selector) => $(selector, box));
        const field = box.closest('[data-field]');
        let stream = null;

        const stop = () => {
            stream?.getTracks().forEach((track) => track.stop());
            stream = null;
            shoot.hidden = true;
            open.hidden = !pick.hidden;
            video.hidden = true;
            frame.hidden = photo === null;
        };
        const keep = (blob) => {
            photo = blob;
            URL.revokeObjectURL(image.src);
            image.src = URL.createObjectURL(blob);
            image.hidden = false;
            open.textContent = 'Take it again';
            stop();
            say(field, '');
        };
        const usePhone = () => {
            pick.hidden = false;
            stop();
        };

        if (!navigator.mediaDevices?.getUserMedia) usePhone();

        open.addEventListener('click', async () => {
            open.hidden = true;
            try {
                stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 1280 }, height: { ideal: 960 } }, audio: false });
            } catch {
                usePhone();

                return;
            }
            image.hidden = true;
            video.hidden = false;
            frame.hidden = false;
            video.srcObject = stream;
            shoot.hidden = false;
            shoot.scrollIntoView({ block: 'end', behavior: 'smooth' });
            video.play().catch(() => {});
        });
        shoot.addEventListener('click', async () => {
            if (video.videoWidth) keep(await toJpeg(video, video.videoWidth, video.videoHeight, { ratio: 3 / 4, longest: 1200 }));
        });
        $('input', pick).addEventListener('change', async (event) => {
            const [file] = event.target.files;
            event.target.value = '';
            if (!file) return;
            try { keep(await shrink(file, { ratio: 3 / 4, longest: 1200 })); } catch { say(field, 'This photo cannot be used. Please take it again.'); }
        });

        return { stop };
    })();

    async function shrink(file, options) {
        const image = new Image();
        image.src = URL.createObjectURL(file);
        await image.decode();
        URL.revokeObjectURL(image.src);

        return toJpeg(image, image.naturalWidth, image.naturalHeight, options);
    }

    // Phones take photos of many megabytes: the picture is cut to shape around its middle and made smaller before it is sent.
    function toJpeg(source, width, height, { ratio = null, longest }) {
        const cutWidth = ratio ? Math.min(width, height * ratio) : width;
        const cutHeight = ratio ? cutWidth / ratio : height;
        const scale = Math.min(1, longest / Math.max(cutWidth, cutHeight));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(cutWidth * scale);
        canvas.height = Math.round(cutHeight * scale);
        canvas.getContext('2d').drawImage(source, (width - cutWidth) / 2, (height - cutHeight) / 2, cutWidth, cutHeight, 0, 0, canvas.width, canvas.height);

        return new Promise((resolve, reject) => { canvas.toBlob((blob) => (blob ? resolve(blob) : reject(new Error('no picture'))), 'image/jpeg', 0.85); });
    }

    $('[data-resume]')?.addEventListener('change', (event) => {
        const field = event.target.closest('[data-field]');
        say(field, whatIsWrong(field));
    });

    /* Signature */

    const signature = (() => {
        const canvas = $('[data-signature]');
        const pen = canvas.getContext('2d');
        const field = canvas.closest('[data-field]');
        let drawn = 0;
        let last = null;

        // Its size is only known once the step is on the screen. A phone turned sideways keeps the drawing.
        const fit = () => {
            if (drawn > 0 || canvas.clientWidth === 0) return;
            canvas.width = canvas.clientWidth * 2;
            canvas.height = canvas.clientHeight * 2;
            clear();
        };
        const clear = () => {
            drawn = 0;
            pen.fillStyle = '#fff';
            pen.fillRect(0, 0, canvas.width, canvas.height);
            Object.assign(pen, { strokeStyle: '#0b1f44', lineWidth: 5, lineCap: 'round', lineJoin: 'round' });
        };
        const point = (event) => {
            const box = canvas.getBoundingClientRect();

            return [((event.clientX - box.left) / box.width) * canvas.width, ((event.clientY - box.top) / box.height) * canvas.height];
        };

        canvas.addEventListener('pointerdown', (event) => {
            canvas.setPointerCapture(event.pointerId);
            last = point(event);
        });
        canvas.addEventListener('pointermove', (event) => {
            if (last === null) return;
            const to = point(event);
            pen.beginPath();
            pen.moveTo(...last);
            pen.lineTo(...to);
            pen.stroke();
            drawn += Math.hypot(to[0] - last[0], to[1] - last[1]);
            last = to;
        });
        ['pointerup', 'pointercancel'].forEach((name) => canvas.addEventListener(name, () => {
            last = null;
            if (signed()) say(field, '');
        }));
        $('[data-clear]').addEventListener('click', clear);

        // A dot or a slip of the finger is not a signature.
        const signed = () => drawn > 150;

        return { fit, signed, blob: () => new Promise((resolve) => { canvas.toBlob(resolve, 'image/png'); }) };
    })();

    /* What is written stays on this phone for three days, or until it is sent. Never the photo, the signature or the Aadhaar number. */

    const draftKey = `information-form:${form.dataset.draft}`;
    const draftAge = 3 * 24 * 60 * 60 * 1000;
    const store = {
        read: () => { try { return JSON.parse(localStorage.getItem(draftKey)); } catch { return null; } },
        write: (draft) => { try { localStorage.setItem(draftKey, JSON.stringify(draft)); } catch { /* storage is blocked or full */ } },
        clear: () => { try { localStorage.removeItem(draftKey); } catch { /* storage is blocked */ } },
    };
    let saving = null;
    let finished = false;

    function keepDraft() {
        clearTimeout(saving);
        if (finished) return;
        const answers = [...new FormData(form)].filter(([name, answer]) => typeof answer === 'string' && !['_token', 'website', 'privacy_consent', 'aadhaar'].includes(name));
        store.write({ at: Date.now(), step: steps.indexOf(current), answers });
    }

    function saveDraft() {
        clearTimeout(saving);
        saving = setTimeout(keepDraft, 250);
    }

    function dropDraft() {
        finished = true;
        clearTimeout(saving);
        store.clear();
    }

    // A phone may close the page behind the camera or another app without any further warning.
    document.addEventListener('visibilitychange', () => { if (document.hidden) keepDraft(); });
    window.addEventListener('pagehide', keepDraft);

    function usableDraft() {
        const draft = store.read();

        return draft && Date.now() - draft.at <= draftAge && draft.answers.some(([name, answer]) => answer && name !== 'submission_key') ? draft : null;
    }

    function restoreDraft(draft) {

        fill(draft.answers);
        $('[data-kept]').hidden = false;

        return draft.step;
    }

    function fill(answers) {
        answers.forEach(([name, answer]) => {
            const [, rows, index] = name.match(/^(\w+)\[(\d+)\]/) ?? [];
            const repeat = rows && $(`[data-repeat="${rows}"]`);
            if (repeat && !$(`[data-row="${index}"]`, repeat)) addRow(repeat, Number(index));
            const controls = $$(`[name="${CSS.escape(name)}"]`);
            if (['radio', 'checkbox'].includes(controls[0]?.type)) controls.forEach((control) => { control.checked = control.value === answer; });
            else if (controls[0]) controls[0].value = controls[0].matches('[data-amount]') ? withCommas(answer) : answer;
        });
    }

    $('[data-restart]').addEventListener('click', () => {
        dropDraft();
        form.reset();
        window.location.reload();
    });

    /* While typing */

    // Commas where the client's currency has them (ClientCurrency::commaPlaces)
    const commaPlaces = new RegExp(`\\B${form.dataset.commaPlaces}`, 'g');
    const withCommas = (text) => text.replace(/\D/g, '').replace(/^0+/, '').replace(commaPlaces, ',');

    let before = { control: null, text: '' };
    form.addEventListener('beforeinput', (event) => { before = { control: event.target, text: event.target.value }; });

    form.addEventListener('input', (event) => {
        const notTaken = event.target.type === 'tel' ? holdMobile(event.target, before.control === event.target ? before.text : '') : '';
        if (event.target.matches('[data-amount]')) event.target.value = withCommas(event.target.value);
        if (event.target.matches('[data-aadhaar]')) event.target.value = event.target.value.replace(/\D/g, '').slice(0, 12).replace(/(\d{4})(?=\d)/g, '$1 ');
        const field = event.target.closest('[data-field]');
        if (field && (notTaken || $('[data-error]', field).textContent)) say(field, notTaken || whatIsWrong(field));
        if (event.target.matches('[name$="[city]"]') && states[event.target.value.trim()]) {
            $('[name$="[state]"]', event.target.closest('[data-address]')).value = states[event.target.value.trim()];
        }
        if (event.target.name === 'mobile') mobileCode.follow();
        applyConditions();
        countMonths();
        saveDraft();
    });

    // A name puts itself right when its field is left, not while a phone's keyboard is still composing the word.
    form.addEventListener('change', (event) => {
        if (!event.target.matches('[data-case]')) return;
        event.target.value = nameCase[event.target.dataset.case](event.target.value);
        saveDraft();
    });

    form.addEventListener('click', (event) => {
        const repeat = event.target.closest('[data-repeat]');
        if (event.target.matches('[data-add]')) {
            const row = addRow(repeat);
            $('input, select', row).focus();
        } else if (event.target.matches('[data-remove]')) {
            event.target.closest('[data-row]').remove();
            numberRows(repeat);
        } else {
            return;
        }
        applyConditions();
        saveDraft();
    });

    /* Sending */

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (nextButton.disabled || !checkStep(current)) return;

        const all = path();
        const position = all.indexOf(current);
        if (position < all.length - 1) {
            $('[data-kept]').hidden = true;
            show(all[position + 1]);

            return;
        }

        // An earlier answer can make another one wrong (married after the family step, say): look at all of them.
        const unfinished = all.find((step) => $$('[data-field]', step).some((field) => shown(field) && whatIsWrong(field) !== ''));
        if (unfinished) {
            show(unfinished);
            checkStep(unfinished);

            return;
        }

        nextButton.disabled = backButton.disabled = true;
        nextButton.textContent = nextButton.dataset.sending;
        problem.textContent = '';
        try {
            await send();
        } catch {
            problem.textContent = 'No connection. Your answers are safe on this phone. Please try again.';
        } finally {
            nextButton.disabled = backButton.disabled = false;
            if (current === path().at(-1)) nextButton.textContent = nextButton.dataset.send;
        }
    });

    // The page was open longer than the session: take its new token and send once more.
    async function post(url, data, again = false) {
        data.set('_token', $('[name="_token"]').value);
        const response = await fetch(url, { method: 'POST', body: data, headers: { Accept: 'application/json' } });
        if (response.status !== 419 || again) return response;

        const page = new DOMParser().parseFromString(await (await fetch(window.location.href)).text(), 'text/html');
        $('[name="_token"]').value = page.querySelector('#information-form [name="_token"]')?.value ?? '';

        return post(url, data, true);
    }

    async function send() {
        const data = new FormData(form);
        if (photo) data.set('photo', photo, 'photo.jpg');
        data.set('signature', await signature.blob(), 'signature.png');
        if (resume()) data.set('resume', resume(), resume().name);

        const response = await post(form.action, data);
        const answer = await response.json().catch(() => ({}));

        if (response.status === 201) {
            dropDraft();
            window.location.replace(answer.redirect);

            return;
        }

        if (response.status === 422 && answer.errors) {
            if (answer.errors.mobile) mobileCode.forget();
            const fields = Object.entries(answer.errors).map(([name, messages]) => [$(`[data-field="${CSS.escape(name)}"]`), messages[0]]).filter(([field]) => field);
            if (fields.length > 0) show(fields[0][0].closest('[data-step]'));
            fields.forEach(([field, message]) => say(field, message));
            fields[0]?.[0].scrollIntoView({ block: 'center' });
            problem.textContent = fields.length > 0 ? 'Please correct what is marked, then send the form again.' : 'Something in the form is not right. Please open the link again and check your answers.';

            return;
        }

        problem.textContent = [409, 410].includes(response.status) ? answer.message
            : response.status === 429 ? 'Many people are sending forms right now. Please wait a minute and try again.'
                : response.status === 413 ? 'Your resume is too large. Please choose a smaller file.'
                    : 'The form could not be sent. Your answers are safe on this phone. Please try again in a minute.';
    }

    /* Begin */

    $$('[data-repeat]').forEach((repeat) => {
        for (let row = 0; row < Number(repeat.dataset.min); row++) addRow(repeat);
        numberRows(repeat);
    });
    // Filled in first from what was sent before; a draft holds all of it, as the candidate left it.
    const draft = usableDraft();
    if (!draft) fill(JSON.parse($('[data-earlier]').textContent));
    const resumeAt = draft ? restoreDraft(draft) : 0;
    mobileCode.follow();
    applyConditions();
    countMonths();
    show(steps[resumeAt], { remember: false, focus: false });
    // Coming back in the middle of the form, the steps before are there to go back to.
    path().slice(0, path().indexOf(current) + 1).forEach((step, index) => history[index === 0 ? 'replaceState' : 'pushState']({ step: steps.indexOf(step) }, ''));
}
