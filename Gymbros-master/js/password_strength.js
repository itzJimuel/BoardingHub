/**
 * Password strength meter for new-password fields: add data-strength-meter to the input.
 * Uses the same 5 checks as Validation::validatePasswordStrength on the server
 * (4-5 = strong, 3 = medium, 0-2 = weak) and the server rejects only "weak".
 */
const PASSWORD_RULES = [
    { label: '8+ characters', test: pw => pw.length >= 8 },
    { label: 'Uppercase letter', test: pw => /[A-Z]/.test(pw) },
    { label: 'Lowercase letter', test: pw => /[a-z]/.test(pw) },
    { label: 'Number', test: pw => /[0-9]/.test(pw) },
    { label: 'Special character', test: pw => /[^a-zA-Z0-9]/.test(pw) }
];

const PASSWORD_LEVELS = {
    weak: { segments: 1, label: 'Weak', hint: "won't be accepted" },
    medium: { segments: 2, label: 'Medium', hint: 'accepted' },
    strong: { segments: 3, label: 'Strong', hint: 'great password' }
};

function passwordLevel(password) {
    const score = PASSWORD_RULES.filter(rule => rule.test(password)).length;
    if (score >= 4) return 'strong';
    if (score >= 3) return 'medium';
    return 'weak';
}

function buildPasswordMeter(input) {
    const meter = document.createElement('div');
    meter.className = 'pw-meter';
    meter.innerHTML = `
        <div class="pw-meter-bar" aria-hidden="true"><span></span><span></span><span></span></div>
        <div class="pw-meter-label" aria-live="polite"></div>
        <ul class="pw-meter-rules"></ul>`;
    meter.querySelector('.pw-meter-rules').append(...PASSWORD_RULES.map(rule => {
        const item = document.createElement('li');
        item.textContent = rule.label;
        return item;
    }));

    // Sit below the field's wrapper (the one positioning the eye icon), not inside it;
    // some pages use .input-with-icon, others a plain position:relative div
    const parent = input.parentElement;
    const anchor = input.closest('.input-with-icon')
        || (getComputedStyle(parent).position === 'relative' ? parent : input);
    anchor.insertAdjacentElement('afterend', meter);

    const update = () => {
        const password = input.value;
        const label = meter.querySelector('.pw-meter-label');
        meter.querySelectorAll('.pw-meter-rules li').forEach((item, i) => {
            item.classList.toggle('is-met', PASSWORD_RULES[i].test(password));
        });

        if (!password) {
            meter.dataset.level = '';
            label.textContent = 'Password strength: not entered yet';
            return;
        }
        const level = passwordLevel(password);
        meter.dataset.level = level;
        label.innerHTML = '';
        const strong = document.createElement('strong');
        strong.textContent = PASSWORD_LEVELS[level].label;
        label.append('Password strength: ', strong, ` (${PASSWORD_LEVELS[level].hint})`);
    };

    input.addEventListener('input', update);
    update();
}

// Confirm-password fields: add data-match-for="<id of the new password input>"
function buildPasswordMatch(confirm) {
    const password = document.getElementById(confirm.dataset.matchFor);
    if (!password) return;

    const note = document.createElement('div');
    note.className = 'pw-match';
    note.setAttribute('aria-live', 'polite');
    const parent = confirm.parentElement;
    const anchor = confirm.closest('.input-with-icon')
        || (getComputedStyle(parent).position === 'relative' ? parent : confirm);
    anchor.insertAdjacentElement('afterend', note);

    const update = () => {
        if (!confirm.value) {
            note.dataset.state = '';
            note.textContent = '';
            return;
        }
        const matches = confirm.value === password.value;
        note.dataset.state = matches ? 'match' : 'mismatch';
        note.innerHTML = matches
            ? '<i class="fas fa-check-circle" aria-hidden="true"></i> Passwords match'
            : '<i class="fas fa-times-circle" aria-hidden="true"></i> Passwords do not match';
    };
    confirm.addEventListener('input', update);
    password.addEventListener('input', update);
    update();
}

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('input[data-strength-meter]').forEach(buildPasswordMeter);
    document.querySelectorAll('input[data-match-for]').forEach(buildPasswordMatch);
});
