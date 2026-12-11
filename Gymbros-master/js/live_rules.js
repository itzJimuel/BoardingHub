/**
 * Live field checks for the sign-up style forms (Register, First Login Setup, Password Recovery).
 * Every broken rule is listed under the field in red, the same way the Edit User modal does it.
 * The rules mirror the server checks in includes/validation.php, which still run on submit.
 */
(function () {
    const SPECIALS = /[<>{}[\]$%^&*()+|~=`]/;

    function nameErrors(value) {
        const v = value.trim();
        const errors = [];
        if (/[^A-Za-z0-9\s]/.test(v)) errors.push('Special characters are not allowed');
        if (/\d/.test(v)) errors.push('Numbers are not allowed');
        if (/\s{2,}/.test(value.replace(/^\s+|\s+$/g, ''))) errors.push('Double spaces are not allowed');
        if (/([a-z])\1\1/i.test(v)) errors.push('Three identical letters in a row are not allowed');
        if (/^[A-Z\s]+$/.test(v) && v.replace(/\s/g, '').length > 1) errors.push('All capital letters are not allowed');
        if (!/^[A-Z]/.test(v)) errors.push('Must start with a capital letter');
        if (!errors.length && v.split(/\s+/).some(w => !/^[A-Z][a-z]*$/.test(w))) {
            errors.push('Each word must start with a capital letter followed by lowercase letters');
        }
        return errors;
    }

    function addressErrors(value) {
        return SPECIALS.test(value) ? ['Special characters like ( ) $ % * are not allowed'] : [];
    }

    function birthdateErrors(value) {
        const birth = new Date(value + 'T00:00:00');
        if (isNaN(birth)) return ['Enter a valid date'];
        const today = new Date();
        if (birth > today) return ['Birthdate cannot be in the future'];
        let age = today.getFullYear() - birth.getFullYear();
        if (today < new Date(today.getFullYear(), birth.getMonth(), birth.getDate())) age--;
        return age < 18 ? ['Must be at least 18 years old'] : [];
    }

    // Same scoring as Validation::validatePasswordStrength: 8+ characters is a must,
    // then at least 3 of the 5 checks (only "weak" passwords are refused)
    function passwordErrors(value) {
        if (value.length > 128) return ['Must be 128 characters or fewer'];
        const checks = [
            [value.length >= 8, 'At least 8 characters'],
            [/[A-Z]/.test(value), 'Include an uppercase letter'],
            [/[a-z]/.test(value), 'Include a lowercase letter'],
            [/\d/.test(value), 'Include a number'],
            [/[^a-zA-Z0-9]/.test(value), 'Include a special character']
        ];
        const score = checks.filter(c => c[0]).length;
        if (value.length >= 8 && score >= 3) return [];
        const missing = checks.filter(c => !c[0]).map(c => c[1]);
        return value.length < 8 ? ['Must be at least 8 characters', ...missing.slice(1)] : ['Password is too weak', ...missing];
    }
    const req = label => ({ label, required: true });
    const RULES = {
        first_name: { ...req('First Name'), check: nameErrors },
        middle_name: { label: 'Middle Name', check: nameErrors },
        last_name: { ...req('Last Name'), check: nameErrors },
        extension_name: {
            label: 'Extension Name',
            check: v => ['jr', 'sr', 'i', 'ii', 'iii', 'iv', 'v', 'vi', 'vii', 'viii', 'ix', 'x']
                .includes(v.trim().replace(/\./g, '').toLowerCase()) ? [] : ['Use Jr, Sr, I, II, III, IV, V and so on']
        },
        email: {
            ...req('Email Address'),
            check: v => /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v.trim()) ? [] : ['Enter a valid email address, e.g. juan@gmail.com']
        },
        birthdate: { ...req('Birthdate'), check: birthdateErrors },
        sex: { ...req('Sex'), check: () => [] },
        province: { ...req('Province'), check: addressErrors },
        city_municipality: { ...req('City/Municipality'), check: addressErrors },
        barangay: { ...req('Barangay'), check: addressErrors },
        purok_street: { ...req('Purok/Street'), check: addressErrors },
        country: { ...req('Country'), check: addressErrors },
        zip_code: {
            ...req('Zip Code'),
            check: v => {
                const z = v.trim();
                const errors = [];
                if (!/^\d*$/.test(z)) errors.push('Numbers only');
                if (z.length < 4 || z.length > 10) errors.push('Must be 4-10 digits');
                return errors;
            }
        },
        username: {
            ...req('Username'),
            check: v => {
                const errors = [];
                if (/\s/.test(v)) errors.push('Spaces are not allowed');
                if (!/^[a-zA-Z0-9._@!#$*\s-]*$/.test(v)) errors.push('Only letters, numbers and . _ - @ ! # $ * are allowed');
                if (v.length < 3 || v.length > 20) errors.push('Must be 3-20 characters long');
                return errors;
            }
        },
        user_id: { ...req('User ID'), check: () => [] },
        password: { ...req('Password'), check: passwordErrors },
        new_password: { ...req('New Password'), check: passwordErrors },
        confirm_password: {
            ...req('Confirm Password'),
            check: (v, input) => {
                const form = input.form;
                const other = form && (form.querySelector('[name="new_password"]') || form.querySelector('[name="password"]'));
                return other && v !== other.value ? ['Passwords do not match'] : [];
            }
        }
    };
    for (let i = 1; i <= 3; i++) {
        RULES[`security_question${i}`] = {
            ...req(`Security Question ${i}`),
            check: (v, input) => {
                const form = input.form;
                const same = [...form.querySelectorAll('select[name^="security_question"]')]
                    .some(s => s !== input && s.value === v);
                return same ? ['Choose a different question for each box'] : [];
            }
        };
        RULES[`security_answer${i}`] = {
            ...req(`Answer ${i}`),
            check: v => v.trim().length < 2 ? ['Must be at least 2 characters'] : (v.length > 100 ? ['Must be 100 characters or fewer'] : [])
        };
    }

    function ruleFor(input) {
        return RULES[input.name] || null;
    }

    function errorsFor(input) {
        const rule = ruleFor(input);
        if (!rule) return [];
        const value = input.value || '';
        if (value.trim() === '') return rule.required ? [`${rule.label} is required`] : [];
        return rule.check(value, input);
    }

    function errorBox(input) {
        const group = input.closest('.form-group') || input.parentNode;
        let box = group.querySelector(':scope > .live-errors');
        if (!box) {
            box = document.createElement('div');
            box.className = 'live-errors';
            box.id = `${input.name}-live-errors`;
            box.setAttribute('aria-live', 'polite');
            group.appendChild(box);
            input.setAttribute('aria-describedby', box.id);
        }
        return box;
    }

    function show(input) {
        const errors = errorsFor(input);
        const box = errorBox(input);
        box.innerHTML = '';
        errors.forEach(msg => {
            const line = document.createElement('span');
            line.innerHTML = '<i class="fas fa-exclamation-circle" aria-hidden="true"></i> ';
            line.append(msg);
            box.append(line);
        });
        box.style.display = errors.length ? 'flex' : 'none';
        input.classList.toggle('is-invalid', errors.length > 0);
        input.classList.toggle('is-valid', errors.length === 0 && (input.value || '').trim() !== '');
        input.setAttribute('aria-invalid', errors.length ? 'true' : 'false');
        return errors.length === 0;
    }

    const isVisible = el => !!(el.offsetParent || el.getClientRects().length);

    // Checks every visible field in a scope; returns the first bad one (or null)
    function checkAll(scope) {
        const bad = [];
        scope.querySelectorAll('input, select, textarea').forEach(input => {
            if (!ruleFor(input) || input.type === 'hidden' || !isVisible(input)) return;
            input.dataset.touched = '1';
            if (!show(input)) bad.push(input);
        });
        summarize(scope, bad);
        return bad[0] || null;
    }

    // Banner above the fields: how many need fixing, each name a link to that field
    function summarize(scope, bad) {
        let box = scope.querySelector(':scope > .live-summary');
        if (!bad.length) { if (box) box.remove(); return; }
        if (!box) {
            box = document.createElement('div');
            box.className = 'live-summary';
            box.setAttribute('role', 'alert');
            const first = [...scope.children].find(el => !(el.tagName === 'INPUT' && el.type === 'hidden'));
            scope.insertBefore(box, first || null);
        }
        box.innerHTML = '';
        const head = document.createElement('strong');
        head.innerHTML = '<i class="fas fa-exclamation-triangle" aria-hidden="true"></i> ';
        head.append(bad.length === 1 ? 'Please fix 1 field before continuing:' : `Please fix ${bad.length} fields before continuing:`);
        const list = document.createElement('div');
        list.className = 'live-summary-links';
        bad.forEach(input => {
            const link = document.createElement('button');
            link.type = 'button';
            link.textContent = ruleFor(input).label;
            link.addEventListener('click', () => { input.focus(); input.scrollIntoView({ block: 'center', behavior: 'smooth' }); });
            list.append(link);
        });
        box.append(head, list);
        box.classList.remove('is-shaking');
        void box.offsetWidth;
        box.classList.add('is-shaking');
        box.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    }

    function wire(form) {
        form.noValidate = true;
        form.classList.add('has-live-rules');
        form.querySelectorAll('input, select, textarea').forEach(input => {
            if (!ruleFor(input) || input.type === 'hidden') return;
            const run = () => {
                if (input.dataset.touched) show(input);
                const summary = form.querySelector('.live-summary');
                if (summary && !form.querySelector('.is-invalid')) summary.remove();
                // Re-check the partner field when one side of a pair changes
                if (/password$/.test(input.name)) {
                    const confirm = form.querySelector('[name="confirm_password"]');
                    if (confirm && confirm !== input && confirm.dataset.touched) show(confirm);
                }
                if (input.name.startsWith('security_question')) {
                    form.querySelectorAll('select[name^="security_question"]').forEach(s => { if (s.dataset.touched) show(s); });
                }
            };
            input.addEventListener('input', () => { input.dataset.touched = '1'; run(); });
            input.addEventListener('change', () => { input.dataset.touched = '1'; run(); });
            input.addEventListener('blur', () => { input.dataset.touched = '1'; run(); });
            if (input.value) { input.dataset.touched = '1'; show(input); }
        });

        form.addEventListener('submit', e => {
            const bad = checkAll(form);
            if (bad) {
                e.preventDefault();
                e.stopImmediatePropagation();
                bad.focus();
            }
        }, true);
    }

    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('form[data-live-rules]').forEach(wire);

        // Multi-step Register form: Next only moves on when the current step is clean
        document.addEventListener('click', e => {
            const next = e.target.closest('.btn-next');
            if (!next) return;
            const step = next.closest('.form-step');
            if (!step || !step.closest('form[data-live-rules]')) return;
            const bad = checkAll(step);
            if (bad) {
                e.preventDefault();
                e.stopImmediatePropagation();
                bad.focus();
            }
        }, true);
    });
})();
