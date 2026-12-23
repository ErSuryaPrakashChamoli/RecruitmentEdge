/*
 * A box to sign in with a finger or a mouse, on a canvas: the information form and the offer page both use it. Its size is
 * only known once it is on the screen, so fit() is called then; a phone turned sideways keeps the drawing. A dot or a slip
 * of the finger is not a signature. The server checks the picture again (SignaturePicture).
 */

export function signaturePad(canvas, { onEnd = () => {} } = {}) {
    const pen = canvas.getContext('2d');
    let drawn = 0;
    let last = null;

    const clear = () => {
        drawn = 0;
        pen.fillStyle = '#fff';
        pen.fillRect(0, 0, canvas.width, canvas.height);
        Object.assign(pen, { strokeStyle: '#0b1f44', lineWidth: 5, lineCap: 'round', lineJoin: 'round' });
    };
    const fit = () => {
        if (drawn > 0 || canvas.clientWidth === 0) return;
        canvas.width = canvas.clientWidth * 2;
        canvas.height = canvas.clientHeight * 2;
        clear();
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
        onEnd();
    }));

    return {
        fit,
        clear,
        signed: () => drawn > 150,
        blob: () => new Promise((resolve) => { canvas.toBlob(resolve, 'image/png'); }),
        dataUrl: () => canvas.toDataURL('image/png'),
    };
}
