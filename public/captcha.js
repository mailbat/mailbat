/*
 * The proof-of-work captcha of the Mailbat subscription forms (see App\Actions\ProofOfWorkCaptcha).
 *
 * Every form with a data-mailbat-captcha attribute (the address of its challenge) gets the challenge as soon as the
 * page loads, and the browser finds the secret number in the background: the SHA-256 hash of the salt and the number
 * that matches the challenge. The solution goes into the form's hidden mailbat_captcha field. A visitor who submits
 * sooner waits for it. It has no dependencies and runs on http pages too, where crypto.subtle is not available.
 */
(function () {
    'use strict';

    var K = [
        0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
        0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
        0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
        0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
        0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
        0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
        0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
        0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2
    ];
    var W = new Array(64);

    /* The SHA-256 hash of an ASCII string (the salt is ASCII and the number digits), as hex. */
    function sha256(text) {
        var length = text.length;
        var blockCount = ((length + 8) >> 6) + 1;
        var words = new Array(blockCount * 16);
        var i;

        for (i = 0; i < words.length; i++) {
            words[i] = 0;
        }
        for (i = 0; i < length; i++) {
            words[i >> 2] |= (text.charCodeAt(i) & 0xff) << (24 - (i % 4) * 8);
        }
        words[length >> 2] |= 0x80 << (24 - (length % 4) * 8);
        words[blockCount * 16 - 1] = length * 8;

        var h0 = 0x6a09e667, h1 = 0xbb67ae85, h2 = 0x3c6ef372, h3 = 0xa54ff53a;
        var h4 = 0x510e527f, h5 = 0x9b05688c, h6 = 0x1f83d9ab, h7 = 0x5be0cd19;

        for (var block = 0; block < words.length; block += 16) {
            var a = h0, b = h1, c = h2, d = h3, e = h4, f = h5, g = h6, h = h7;

            for (i = 0; i < 64; i++) {
                if (i < 16) {
                    W[i] = words[block + i] | 0;
                } else {
                    var w15 = W[i - 15], w2 = W[i - 2];
                    var s0 = ((w15 >>> 7) | (w15 << 25)) ^ ((w15 >>> 18) | (w15 << 14)) ^ (w15 >>> 3);
                    var s1 = ((w2 >>> 17) | (w2 << 15)) ^ ((w2 >>> 19) | (w2 << 13)) ^ (w2 >>> 10);
                    W[i] = (W[i - 16] + s0 + W[i - 7] + s1) | 0;
                }

                var S1 = ((e >>> 6) | (e << 26)) ^ ((e >>> 11) | (e << 21)) ^ ((e >>> 25) | (e << 7));
                var t1 = (h + S1 + ((e & f) ^ (~e & g)) + K[i] + W[i]) | 0;
                var S0 = ((a >>> 2) | (a << 30)) ^ ((a >>> 13) | (a << 19)) ^ ((a >>> 22) | (a << 10));
                var t2 = (S0 + ((a & b) ^ (a & c) ^ (b & c))) | 0;

                h = g; g = f; f = e; e = (d + t1) | 0;
                d = c; c = b; b = a; a = (t1 + t2) | 0;
            }

            h0 = (h0 + a) | 0; h1 = (h1 + b) | 0; h2 = (h2 + c) | 0; h3 = (h3 + d) | 0;
            h4 = (h4 + e) | 0; h5 = (h5 + f) | 0; h6 = (h6 + g) | 0; h7 = (h7 + h) | 0;
        }

        return [h0, h1, h2, h3, h4, h5, h6, h7].map(function (word) {
            return ('00000000' + (word >>> 0).toString(16)).slice(-8);
        }).join('');
    }

    /* Find the number in slices, so the page stays responsive; calls back with it, or with null if there is none. */
    function solve(challenge, done) {
        var number = 0;

        function work() {
            var sliceEnd = Math.min(number + 5000, challenge.maxnumber);

            for (; number <= sliceEnd; number++) {
                if (sha256(challenge.salt + number) === challenge.challenge) {
                    return done(number);
                }
            }

            return number > challenge.maxnumber ? done(null) : setTimeout(work, 0);
        }

        work();
    }

    function protect(form) {
        var field = form.querySelector('input[name="mailbat_captcha"]');
        var waitingSubmit = false;
        var failed = false;

        if (!field || !window.fetch || !window.JSON || !window.btoa) {
            return;
        }

        /* Without a solution the form is sent as it is, and the server asks again on the form's page. */
        function fail() {
            failed = true;

            if (waitingSubmit) {
                form.submit();
            }
        }

        form.addEventListener('submit', function (event) {
            if (field.value === '' && !failed) {
                event.preventDefault();
                waitingSubmit = true;

                var button = form.querySelector('[type="submit"]');

                if (button) {
                    button.disabled = true;
                }
            }
        });

        fetch(form.getAttribute('data-mailbat-captcha'), { credentials: 'omit' })
            .then(function (response) { return response.json(); })
            .then(function (challenge) {
                solve(challenge, function (number) {
                    if (number === null) {
                        return fail();
                    }

                    var solution = {
                        algorithm: challenge.algorithm,
                        challenge: challenge.challenge,
                        number: number,
                        salt: challenge.salt,
                        signature: challenge.signature
                    };
                    field.value = window.btoa(JSON.stringify(solution));

                    if (waitingSubmit) {
                        form.submit();
                    }
                });
            })
            .catch(fail);
    }

    function start() {
        var forms = document.querySelectorAll('form[data-mailbat-captcha]');

        for (var i = 0; i < forms.length; i++) {
            protect(forms[i]);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
