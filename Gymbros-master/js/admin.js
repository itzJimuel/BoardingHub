/* Admin Panel Interactive Script - GymBros */

function getAdminApiUrl() {
    return window.location.pathname.includes('/php/') ? 'admin_actions.php' : '../php/admin_actions.php';
}

document.addEventListener('DOMContentLoaded', () => {
    initAdminTabs();
    initFilterAndSearch();
    initDeleteRequestsFilter();
    initModals();
    initSidebarToggle();
});

function initSidebarToggle() {
    const toggleBtn = document.getElementById('sidebarToggleBtn');
    const sidebar = document.getElementById('adminSidebar');
    if (toggleBtn && sidebar) {
        toggleBtn.addEventListener('click', () => {
            sidebar.classList.toggle('active');
        });
    }
}

// Toast Notification System
function showToast(message, type = 'success') {
    let container = document.getElementById('admin-toast-container');
    if (!container) {
        container = document.createElement('div');
        container.id = 'admin-toast-container';
        document.body.appendChild(container);
    }

    const toast = document.createElement('div');
    toast.className = `admin-toast ${type}`;
    const icon = type === 'success' ? 'fa-check-circle' : 'fa-exclamation-circle';
    toast.innerHTML = `<i class="fas ${icon}"></i> <span>${escapeHtml(message)}</span>`;

    container.appendChild(toast);

    setTimeout(() => {
        toast.style.opacity = '0';
        toast.style.transform = 'translateX(100%)';
        toast.style.transition = 'all 0.3s ease';
        setTimeout(() => toast.remove(), 300);
    }, 4000);
}

// Styled replacement for alert()/confirm(). Resolves with the value of the button
// that closed the dialog, or '' when it was dismissed with Esc.
function showAdminDialog({ tone = 'info', icon = 'fa-circle-info', title, message, content = [], actions, dismissible = true }) {
    const dialog = document.createElement('dialog');
    const titleId = 'bh-alert-title-' + Date.now();
    dialog.className = 'bh-dialog bh-alert';
    dialog.setAttribute('aria-labelledby', titleId);

    const body = document.createElement('div');
    body.className = 'bh-alert-body';

    const iconBox = document.createElement('div');
    iconBox.className = `bh-alert-icon is-${tone}`;
    iconBox.innerHTML = `<i class="fas ${icon}" aria-hidden="true"></i>`;

    const heading = document.createElement('h2');
    heading.id = titleId;
    heading.className = 'bh-alert-title';
    heading.textContent = title;
    body.append(iconBox, heading);

    if (message) {
        const text = document.createElement('p');
        text.className = 'bh-alert-message';
        text.textContent = message;
        body.append(text);
    }
    body.append(...content);

    const buttons = document.createElement('form');
    buttons.method = 'dialog';
    buttons.className = 'bh-alert-actions';
    (actions || [{ label: 'OK', value: 'ok', variant: 'primary', autofocus: true }]).forEach(action => {
        const btn = document.createElement('button');
        btn.value = action.value;
        btn.className = `btn-dialog-${action.variant || 'secondary'}`;
        btn.autofocus = Boolean(action.autofocus);
        if (action.icon) btn.innerHTML = `<i class="fas ${action.icon}" aria-hidden="true"></i> `;
        btn.append(action.label);
        buttons.append(btn);
    });

    dialog.append(body, buttons);
    if (!dismissible) dialog.addEventListener('cancel', (e) => e.preventDefault());
    document.body.append(dialog);
    dialog.showModal();
    dialog.scrollTop = 0; // focusing a bottom button must not hide the title on short screens

    return new Promise(resolve => {
        dialog.addEventListener('close', () => {
            resolve(dialog.returnValue);
            setTimeout(() => dialog.remove(), 300); // let the exit transition finish
        }, { once: true });
    });
}

function createAlertNote(tone, icon, heading, text) {
    const note = document.createElement('div');
    note.className = `bh-alert-note is-${tone}`;
    note.innerHTML = `<i class="fas ${icon}" aria-hidden="true"></i>`;

    const copy = document.createElement('div');
    if (heading) {
        const strong = document.createElement('strong');
        strong.textContent = heading;
        copy.append(strong);
    }
    copy.append(text);
    note.append(copy);
    return note;
}

function createCopyField(label, value, variant = '') {
    const field = document.createElement('div');
    field.className = 'bh-copy-field' + (variant ? ` is-${variant}` : '');

    const text = document.createElement('div');
    const labelEl = document.createElement('span');
    labelEl.className = 'bh-copy-field-label';
    labelEl.textContent = label;
    const valueEl = document.createElement('span');
    valueEl.className = 'bh-copy-field-value';
    valueEl.textContent = value;
    text.append(labelEl, valueEl);

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'bh-copy-btn';
    btn.setAttribute('aria-label', `Copy ${label.toLowerCase()}`);
    btn.innerHTML = '<i class="fas fa-copy" aria-hidden="true"></i> <span>Copy</span>';
    btn.addEventListener('click', () => copyFieldValue(btn, valueEl));

    field.append(text, btn);
    return field;
}

async function copyFieldValue(button, valueEl) {
    const icon = button.querySelector('i');
    const label = button.querySelector('span');
    try {
        await navigator.clipboard.writeText(valueEl.textContent);
        icon.className = 'fas fa-check';
        label.textContent = 'Copied';
        button.classList.add('is-copied');
    } catch (err) {
        // The Clipboard API needs HTTPS or localhost; select the text so it can be copied by hand
        window.getSelection().selectAllChildren(valueEl);
        label.textContent = 'Press Ctrl+C';
    }
    clearTimeout(button.resetTimer);
    button.resetTimer = setTimeout(() => {
        icon.className = 'fas fa-copy';
        label.textContent = 'Copy';
        button.classList.remove('is-copied');
    }, 2000);
}

function escapeHtml(text) {
    if (!text) return '';
    return String(text).replace(/[&<>"']/g, (m) => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#039;'
    })[m]);
}

// Tab Switching Logic
function initAdminTabs() {
    const tabBtns = document.querySelectorAll('.tab-btn');
    const tabPanes = document.querySelectorAll('.admin-tab-pane');

    tabBtns.forEach(btn => {
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            const targetTab = btn.getAttribute('data-tab');
            if (!targetTab) return;

            tabBtns.forEach(b => b.classList.remove('active'));
            tabPanes.forEach(p => p.classList.add('hidden'));

            btn.classList.add('active');
            const pane = document.getElementById(`tab-${targetTab}`);
            if (pane) {
                pane.classList.remove('hidden');
            }

            // Sync URL query parameter without full reload
            const url = new URL(window.location.href);
            url.searchParams.set('tab', targetTab);
            window.history.replaceState({}, '', url.toString());
        });
    });
}

// Search & Filter Logic (Client-side real-time filtering by Employee ID / Name / Username / Role / Status)
function initFilterAndSearch() {
    const searchInput = document.getElementById('search-employee-id');
    const roleFilter = document.getElementById('filter-role');
    const statusFilter = document.getElementById('filter-status');

    function filterTable() {
        const query = (searchInput ? searchInput.value : '').toLowerCase().trim();
        const role = (roleFilter ? roleFilter.value : '').toLowerCase();
        const status = (statusFilter ? statusFilter.value : '').toLowerCase();

        const rows = document.querySelectorAll('#all-users-table-body tr');

        rows.forEach(row => {
            const empId = row.getAttribute('data-empid') || '';
            const username = row.getAttribute('data-username') || '';
            const fullname = row.getAttribute('data-fullname') || '';
            const userRole = row.getAttribute('data-role') || '';
            const userStatus = row.getAttribute('data-status') || '';

            const matchesSearch = !query || 
                empId.toLowerCase().includes(query) || 
                username.toLowerCase().includes(query) || 
                fullname.toLowerCase().includes(query);

            const matchesRole = !role || userRole.toLowerCase() === role;
            const matchesStatus = !status || userStatus.toLowerCase() === status;

            if (matchesSearch && matchesRole && matchesStatus) {
                row.style.display = '';
            } else {
                row.style.display = 'none';
            }
        });
    }

    if (searchInput) searchInput.addEventListener('input', filterTable);
    if (roleFilter) roleFilter.addEventListener('change', filterTable);
    if (statusFilter) statusFilter.addEventListener('change', filterTable);
}

// Deletion Requests Real-time Live Filter
function initDeleteRequestsFilter() {
    const searchInput = document.getElementById('search-deletion-requests');
    const statusFilter = document.getElementById('filter-deletion-status');

    function filterDeleteTable() {
        const query = (searchInput ? searchInput.value : '').toLowerCase().trim();
        const status = (statusFilter ? statusFilter.value : '').toLowerCase();

        const rows = document.querySelectorAll('#deletion-requests-table-body tr');

        rows.forEach(row => {
            if (!row.getAttribute('data-reqid')) return;
            const target = (row.getAttribute('data-target-user') || '').toLowerCase();
            const requester = (row.getAttribute('data-requester') || '').toLowerCase();
            const reason = (row.getAttribute('data-reason') || '').toLowerCase();
            const reqStatus = (row.getAttribute('data-status') || '').toLowerCase();
            const reqId = (row.getAttribute('data-reqid') || '').toLowerCase();

            const matchesSearch = !query || 
                target.includes(query) || 
                requester.includes(query) || 
                reason.includes(query) ||
                reqId.includes(query) ||
                `#req-${reqId}`.includes(query);

            const matchesStatus = !status || reqStatus === status;

            row.dataset.match = (matchesSearch && matchesStatus) ? '1' : '0';
        });
        delPage = 1;
        renderDeletePage();
    }

    // 5 requests per page, using the same pagination look as the logs page
    let PER_PAGE = 5;
    let delPage = 1;
    const pager = document.getElementById('deletion-pagination');

    function renderDeletePage() {
        const rows = [...document.querySelectorAll('#deletion-requests-table-body tr[data-reqid]')];
        const matched = rows.filter(r => r.dataset.match !== '0');
        const total = matched.length;
        const pages = Math.max(1, Math.ceil(total / PER_PAGE));
        delPage = Math.min(Math.max(1, delPage), pages);
        const start = (delPage - 1) * PER_PAGE;

        rows.forEach(r => { r.style.display = 'none'; });
        matched.slice(start, start + PER_PAGE).forEach(r => { r.style.display = ''; });

        if (!pager) return;
        if (rows.length === 0) { pager.hidden = true; return; }
        pager.hidden = false;

        const btn = (label, page, extra = '', title = '') =>
            `<button type="button" class="page-link-btn ${extra}" data-page="${page}" ${title ? `title="${title}"` : ''} ${extra.includes('disabled') ? 'disabled' : ''}>${label}</button>`;
        const dots = '<span style="color: #64748b; padding: 0 4px;">...</span>';

        let nums = '';
        const from = Math.max(1, delPage - 2), to = Math.min(pages, delPage + 2);
        if (from > 1) { nums += btn(1, 1); if (from > 2) nums += dots; }
        for (let p = from; p <= to; p++) nums += btn(p, p, p === delPage ? 'active' : '');
        if (to < pages) { if (to < pages - 1) nums += dots; nums += btn(pages, pages); }

        const options = [5, 10, 20, 50].map(n => `<option value="${n}" ${n === PER_PAGE ? 'selected' : ''}>${n}</option>`).join('');

        pager.innerHTML = `
            <div class="pagination-info">
                Showing <strong>${total ? start + 1 : 0}</strong> to <strong>${Math.min(start + PER_PAGE, total)}</strong> of <strong>${total}</strong> records
            </div>
            <div class="pagination-controls">
                <label class="page-jump"><span>Rows</span>
                    <select aria-label="Rows per page" data-role="rows">${options}</select>
                    <span>per page</span>
                </label>
                ${btn('<i class="fas fa-chevron-left"></i>', delPage - 1, delPage <= 1 ? 'disabled' : '', 'Previous Page')}
                ${nums}
                ${btn('<i class="fas fa-chevron-right"></i>', delPage + 1, delPage >= pages ? 'disabled' : '', 'Next Page')}
            </div>`;
    }

    if (pager) {
        pager.addEventListener('click', e => {
            const b = e.target.closest('button[data-page]');
            if (!b || b.disabled) return;
            delPage = Number(b.dataset.page);
            renderDeletePage();
        });
        pager.addEventListener('change', e => {
            if (e.target.matches('select[data-role="rows"]')) { PER_PAGE = Number(e.target.value); delPage = 1; renderDeletePage(); }
        });
    }

    if (searchInput) searchInput.addEventListener('input', filterDeleteTable);
    if (statusFilter) statusFilter.addEventListener('change', filterDeleteTable);
    renderDeletePage();
}

// Modal Controllers
function initModals() {
    // Close modal when clicking background overlay or cancel buttons
    document.querySelectorAll('.modal-overlay').forEach(overlay => {
        overlay.addEventListener('click', (e) => {
            if (e.target === overlay) closeModal(overlay.id);
        });
    });

    document.querySelectorAll('.modal-close, .btn-modal-close').forEach(btn => {
        btn.addEventListener('click', () => {
            const modal = btn.closest('.modal-overlay');
            if (modal) closeModal(modal.id);
        });
    });
}

function openModal(modalId) {
    const modal = document.getElementById(modalId);
    if (modal) {
        modal.classList.add('active');
        document.body.style.overflow = 'hidden';
    }
}

function closeModal(modalId) {
    const modal = document.getElementById(modalId);
    if (modal) {
        modal.classList.remove('active');
        document.body.style.overflow = '';
    }
}

// Alias used by inline onclick handlers in dashboard.php
function closeAdminModal(modalId) {
    closeModal(modalId);
}

// Account Status Update (Approve / Block / Pending)
// Asks for the signed-in admin's password before blocking; null means cancelled
async function askPasswordForBlock(userId) {
    const password = await askForSuperAdminPassword(
        'Confirm blocking this account',
        `Enter your password to block account ${userId}. The user won't be able to sign in until the account is unblocked.`,
        'Confirm & Block',
        'fa-ban'
    );
    if (password === null) return null;
    if (password === '') {
        showToast('Please enter your password to block the account.', 'error');
        return null;
    }
    return password;
}

async function updateUserStatus(userId, status) {
    const csrfToken = document.getElementById('csrf_token_val').value;

    let password = '';
    if (status === 'blocked') {
        password = await askPasswordForBlock(userId);
        if (password === null) return;
    } else if (status === 'approved') {
        password = await askForSuperAdminPassword(
            'Confirm approving this account',
            `Enter your password to approve account ${userId}. The user will be able to sign in.`,
            'Confirm & Approve',
            'fa-check-circle',
            'info'
        );
        if (password === null) return;
        if (password === '') {
            showToast('Please enter your password to approve the account.', 'error');
            return;
        }
    }

    fetch(getAdminApiUrl(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'update_status',
            user_id: userId,
            status: status,
            password: password,
            csrf_token: csrfToken
        })
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            showToast(data.message, 'success');
            if (data.self_demoted) {
                setTimeout(() => { window.location.href = 'logout.php'; }, 1800);
            } else {
                setTimeout(() => window.location.reload(), 800);
            }
        } else {
            showToast(data.message, 'error');
        }
    })
    .catch(err => {
        showToast('Network request failed: ' + err, 'error');
    });
}

// Activating a deactivated Super Admin makes them the active one and deactivates you
async function handOverSuperAdmin(userId, username) {
    const choice = await showAdminDialog({
        tone: 'warning',
        icon: 'fa-right-left',
        title: 'Hand over Super Admin access?',
        message: `@${username} will become the active Super Admin. Your account will be deactivated and you'll be signed out. Only one Super Admin can be active at a time, so @${username} can hand access back to you later.`,
        actions: [
            { label: 'Cancel', value: 'cancel', variant: 'secondary', autofocus: true },
            { label: 'Hand over and sign out', value: 'confirm', variant: 'danger' }
        ]
    });
    if (choice === 'confirm') updateUserStatus(userId, 'approved');
}

// Promote an Administrator to Super Admin: as a reserve, or as the new active one (handover)
async function promoteToSuperAdmin(userId, username) {
    const makeChoice = (value, icon, heading, text, extraClass = '') => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = `bh-promote-choice ${extraClass}`;
        btn.innerHTML = `<i class="fas ${icon}" aria-hidden="true"></i><div><strong></strong><span></span></div>`;
        btn.querySelector('strong').textContent = heading;
        btn.querySelector('span').textContent = text;
        btn.addEventListener('click', () => btn.closest('dialog').close(value));
        return btn;
    };
    const choices = document.createElement('div');
    choices.className = 'bh-promote-choices';
    choices.append(
        makeChoice('reserve', 'fa-user-shield', 'Make a reserve Super Admin',
            `@${username} becomes a Super Admin but stays deactivated. You stay the active Super Admin and can hand over access later.`),
        makeChoice('handover', 'fa-right-left', 'Promote and hand over now',
            `@${username} becomes the active Super Admin. Your account is deactivated and you'll be signed out.`, 'is-handover')
    );

    const mode = await showAdminDialog({
        tone: 'info',
        icon: 'fa-arrow-up',
        title: `Promote @${username} to Super Admin?`,
        message: 'Only one Super Admin can be active at a time. Choose how to promote this account.',
        content: [choices],
        actions: [{ label: 'Cancel', value: 'cancel', variant: 'secondary' }]
    });
    if (mode !== 'reserve' && mode !== 'handover') return;

    // Password for both; a handover also needs the username typed back
    const makeField = (id, labelText, type, autocomplete) => {
        const field = document.createElement('div');
        field.className = 'bh-password-confirm';
        field.innerHTML = `<label for="${id}"></label>`;
        field.querySelector('label').innerHTML = `${escapeHtml(labelText)} <span class="required-mark" aria-hidden="true">*</span>`;
        const input = document.createElement('input');
        input.type = type;
        input.id = id;
        input.autocomplete = autocomplete;
        input.spellcheck = false;
        input.addEventListener('keydown', e => {
            if (e.key === 'Enter') {
                e.preventDefault();
                input.closest('dialog').querySelector('button[value="confirm"]').click();
            }
        });
        field.append(input);
        return [field, input];
    };
    const content = [];
    let typedInput = null;
    if (mode === 'handover') {
        const [typedField, input] = makeField('bh-confirm-username', `Type @${username}'s username to confirm`, 'text', 'off');
        typedInput = input;
        typedInput.placeholder = username;
        content.push(typedField);
    }
    const [pwField, pwInput] = makeField('bh-confirm-password', 'Your password', 'password', 'current-password');
    content.push(pwField);
    (typedInput || pwInput).autofocus = true;

    const isHandover = mode === 'handover';
    const confirm = await showAdminDialog({
        tone: isHandover ? 'warning' : 'info',
        icon: 'fa-lock',
        title: isHandover ? 'Confirm handover' : 'Confirm promotion',
        message: isHandover
            ? `@${username} will become the active Super Admin and you'll be signed out right away.`
            : `@${username} will become a reserve Super Admin.`,
        content,
        actions: [
            { label: 'Cancel', value: 'cancel', variant: 'secondary' },
            { label: isHandover ? 'Promote & sign out' : 'Promote', value: 'confirm', variant: isHandover ? 'danger' : 'primary', icon: 'fa-arrow-up' }
        ]
    });
    if (confirm !== 'confirm') return;
    if (pwInput.value === '') {
        showToast('Please enter your password to promote the account.', 'error');
        return;
    }
    if (typedInput && typedInput.value.trim() !== username) {
        showToast('The username you typed does not match. Nothing was changed.', 'error');
        return;
    }

    fetch(getAdminApiUrl(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'promote_superadmin',
            user_id: userId,
            mode,
            password: pwInput.value,
            confirm_username: typedInput ? typedInput.value.trim() : '',
            csrf_token: document.getElementById('csrf_token_val').value
        })
    })
    .then(res => res.json())
    .then(data => {
        showToast(data.message, data.success ? 'success' : 'error');
        if (!data.success) return;
        if (data.self_demoted) setTimeout(() => { window.location.href = 'logout.php'; }, 1800);
        else setTimeout(() => window.location.reload(), 1200);
    })
    .catch(() => showToast('Network error. Nothing was changed, please try again.', 'error'));
}

// One "Change role" button per row: lists the role changes allowed for that account
async function openRoleActions(userId, username, role, actionsCsv) {
    const all = {
        promote: ['fa-arrow-up', 'Promote to Super Admin', 'As a reserve, or hand over access to them now.', 'is-promote'],
        handover: ['fa-right-left', 'Hand over Super Admin access', `@${username} becomes the active Super Admin and you're signed out.`, 'is-handover'],
        demote: ['fa-arrow-down', role === 'superadmin' ? 'Demote to Administrator or Resident' : 'Demote to Resident', 'Lower this account\'s role and privileges.', 'is-demote']
    };
    const choices = document.createElement('div');
    choices.className = 'bh-promote-choices';
    actionsCsv.split(',').filter(key => all[key]).forEach(key => {
        const [icon, heading, text, cls] = all[key];
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = `bh-promote-choice ${cls}`;
        btn.innerHTML = `<i class="fas ${icon}" aria-hidden="true"></i><div><strong></strong><span></span></div>`;
        btn.querySelector('strong').textContent = heading;
        btn.querySelector('span').textContent = text;
        btn.addEventListener('click', () => btn.closest('dialog').close(key));
        choices.append(btn);
    });

    const roleLabel = { superadmin: 'a reserve Super Admin', admin: 'an Administrator', user: 'a Resident' }[role] || role;
    const picked = await showAdminDialog({
        tone: 'info',
        icon: 'fa-user-gear',
        title: `Change @${username}'s role`,
        message: `@${username} is currently ${roleLabel}.`,
        content: [choices],
        actions: [{ label: 'Cancel', value: 'cancel', variant: 'secondary' }]
    });
    if (picked === 'promote') promoteToSuperAdmin(userId, username);
    else if (picked === 'handover') handOverSuperAdmin(userId, username);
    else if (picked === 'demote') demoteAccount(userId, username, role);
}

// Demote a reserve Super Admin (to Administrator or Resident) or an Administrator (to Resident)
async function demoteAccount(userId, username, currentRole) {
    const options = currentRole === 'superadmin'
        ? [
            ['admin', 'fa-user-tie', 'Make an Administrator', 'Gets the standard Administrator privileges. The account becomes Active.'],
            ['user', 'fa-user', 'Make a Resident', 'No admin access at all. The account becomes Active.']
        ]
        : [['user', 'fa-user', 'Make a Resident', 'Loses all admin access and privileges.']];

    const choices = document.createElement('div');
    choices.className = 'bh-promote-choices';
    options.forEach(([value, icon, heading, text]) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'bh-promote-choice is-demote';
        btn.innerHTML = `<i class="fas ${icon}" aria-hidden="true"></i><div><strong></strong><span></span></div>`;
        btn.querySelector('strong').textContent = heading;
        btn.querySelector('span').textContent = text;
        btn.addEventListener('click', () => btn.closest('dialog').close(value));
        choices.append(btn);
    });

    const fromLabel = currentRole === 'superadmin' ? 'a Super Admin' : 'an Administrator';
    const to = await showAdminDialog({
        tone: 'warning',
        icon: 'fa-arrow-down',
        title: `Demote @${username}?`,
        message: `@${username} is currently ${fromLabel}. If they're signed in, the change applies on their next click.`,
        content: [choices],
        actions: [{ label: 'Cancel', value: 'cancel', variant: 'secondary' }]
    });
    if (to !== 'admin' && to !== 'user') return;

    const toLabel = to === 'admin' ? 'an Administrator' : 'a Resident';
    const password = await askForSuperAdminPassword(
        'Confirm demotion',
        `Enter your password to make @${username} ${toLabel}.`,
        'Confirm & Demote',
        'fa-arrow-down'
    );
    if (password === null) return;
    if (password === '') {
        showToast('Please enter your password to demote the account.', 'error');
        return;
    }

    fetch(getAdminApiUrl(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'demote_account',
            user_id: userId,
            to,
            password,
            csrf_token: document.getElementById('csrf_token_val').value
        })
    })
    .then(res => res.json())
    .then(data => {
        showToast(data.message, data.success ? 'success' : 'error');
        if (data.success) setTimeout(() => window.location.reload(), 1200);
    })
    .catch(() => showToast('Network error. Nothing was changed, please try again.', 'error'));
}

// Edit User Info Modal Loader & Handler
function openEditUserModal(userId) {
    const csrfToken = document.getElementById('csrf_token_val').value;

    fetch(getAdminApiUrl(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'get_user_details',
            user_id: userId,
            csrf_token: csrfToken
        })
    })
    .then(res => res.json())
    .then(data => {
        if (data.success && data.user) {
            const u = data.user;
            document.getElementById('edit-id-number').value = u.id_number;
            document.getElementById('edit-username').value = u.username;
            clearEditFieldMarks();
            document.getElementById('edit-firstname').value = u.first_name;
            document.getElementById('edit-middlename').value = u.middle_name || '';
            document.getElementById('edit-lastname').value = u.last_name;
            document.getElementById('edit-email').value = u.email;
            document.getElementById('edit-birthdate').value = u.birthdate;
            document.getElementById('edit-sex').value = u.sex;
            document.getElementById('edit-purok').value = u.purok_street;
            document.getElementById('edit-barangay').value = u.barangay;
            document.getElementById('edit-city').value = u.city_municipality;
            document.getElementById('edit-province').value = u.province;
            document.getElementById('edit-zip').value = u.zip_code;
            
            const roleSelect = document.getElementById('edit-role');
            if (roleSelect) roleSelect.value = u.role;
            const statusSelect = document.getElementById('edit-status');
            if (statusSelect) {
                statusSelect.value = u.status;
                statusSelect.dataset.original = u.status;
            }

            // The role field only exists for Super Admins, who can't demote or deactivate themselves
            const currentUserIdEl = document.getElementById('current-user-id');
            const isOwnSuperAdminAccount = roleSelect && currentUserIdEl && u.id_number === currentUserIdEl.value;
            [roleSelect, statusSelect].forEach(select => {
                if (!select) return;
                select.disabled = Boolean(isOwnSuperAdminAccount);
                select.title = isOwnSuperAdminAccount ? 'To step down, hand over access to another Super Admin' : '';
            });
            // A Super Admin's role only changes through the Demote button
            if (roleSelect && u.role === 'superadmin' && !isOwnSuperAdminAccount) {
                roleSelect.disabled = true;
                roleSelect.title = 'Use the Demote button in the Accounts Console to change this role';
            }

            if (roleSelect) {
                const superAdminOption = roleSelect.querySelector('option[value="superadmin"]');
                // Promotion goes through the Promote button, so this option only shows for existing Super Admins
                superAdminOption.hidden = u.role !== 'superadmin';
                superAdminOption.disabled = u.role !== 'superadmin';
                superAdminOption.textContent = 'Super Administrator';
            }

            openModal('modal-edit-user');
        } else {
            showToast(data.message || 'Failed to load user details', 'error');
        }
    });
}

async function submitEditUserForm(e) {
    e.preventDefault();
    if (!validateEditForm()) return;

    const editingId = document.getElementById('edit-id-number').value;
    const currentUserIdEl = document.getElementById('current-user-id');
    const roleSelect = document.getElementById('edit-role');
    const statusSelect = document.getElementById('edit-status');
    const promotingToActiveSuperadmin = roleSelect && statusSelect &&
        roleSelect.value === 'superadmin' && statusSelect.value === 'approved' &&
        currentUserIdEl && editingId !== currentUserIdEl.value;

    if (promotingToActiveSuperadmin) {
        const username = document.getElementById('edit-username').value;
        const choice = await showAdminDialog({
            tone: 'warning',
            icon: 'fa-right-left',
            title: 'Hand over Super Admin access?',
            message: `@${username} will become the active Super Admin. Your account will be deactivated and you'll be signed out. Only one Super Admin can be active at a time, so @${username} can hand access back to you later.`,
            actions: [
                { label: 'Cancel', value: 'cancel', variant: 'secondary', autofocus: true },
                { label: 'Hand over and sign out', value: 'confirm', variant: 'danger' }
            ]
        });
        if (choice !== 'confirm') return;
    }

    const csrfToken = document.getElementById('csrf_token_val').value;

    const payload = {
        action: 'update_user_info',
        csrf_token: csrfToken,
        id_number: document.getElementById('edit-id-number').value,
        username: document.getElementById('edit-username').value,
        first_name: document.getElementById('edit-firstname').value,
        middle_name: document.getElementById('edit-middlename').value,
        last_name: document.getElementById('edit-lastname').value,
        email: document.getElementById('edit-email').value,
        birthdate: document.getElementById('edit-birthdate').value,
        sex: document.getElementById('edit-sex').value,
        purok_street: document.getElementById('edit-purok').value,
        barangay: document.getElementById('edit-barangay').value,
        city_municipality: document.getElementById('edit-city').value,
        province: document.getElementById('edit-province').value,
        zip_code: document.getElementById('edit-zip').value
    };

    if (roleSelect && !roleSelect.disabled) payload.role = roleSelect.value;
    if (statusSelect && !statusSelect.disabled) payload.status = statusSelect.value;

    // Every save needs the signed-in admin's password
    const password = await askForSuperAdminPassword(
        'Confirm account changes',
        `Enter your password to save the changes to @${payload.username}'s account.`,
        'Confirm & Save',
        'fa-floppy-disk',
        'info'
    );
    if (password === null) return;
    if (password === '') {
        showToast('Please enter your password to save the changes.', 'error');
        return;
    }
    payload.password = password;

    fetch(getAdminApiUrl(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            showToast(data.message, 'success');
            closeModal('modal-edit-user');
            if (data.self_demoted) {
                setTimeout(() => { window.location.href = 'logout.php'; }, 1800);
            } else {
                setTimeout(() => window.location.reload(), 800);
            }
        } else {
            showToast(data.message, 'error');
        }
    });
}

// Privileges Modal Loader & Handler (Super Admin Only)
function openPrivilegesModal(userId) {
    const csrfToken = document.getElementById('csrf_token_val').value;

    fetch(getAdminApiUrl(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'get_user_details',
            user_id: userId,
            csrf_token: csrfToken
        })
    })
    .then(res => res.json())
    .then(data => {
        if (data.success && data.user) {
            const u = data.user;
            const targetIdEl = document.getElementById('priv-target-user-id');
            const targetNameEl = document.getElementById('priv-target-name');
            if (targetIdEl) targetIdEl.value = u.id_number;
            if (targetNameEl) targetNameEl.innerText = `${u.first_name} ${u.last_name} (@${u.username})`;

            let privs = {};
            try {
                privs = u.privileges ? (typeof u.privileges === 'object' ? u.privileges : JSON.parse(u.privileges)) : {};
            } catch (e) {
                privs = {};
            }

            const privKeys = [
                'can_approve_users', 'can_block_users', 'can_update_info', 'can_manage_roles', 'can_create_accounts',
                'can_delete_users', 'can_manage_requests', 'can_give_privileges',
                'can_view_reports', 'can_export_logs',
                'can_manage_classes', 'can_manage_bookings', 'can_manage_metrics'
            ];

            privKeys.forEach(key => {
                const el = document.getElementById('priv_' + key);
                if (el) {
                    el.checked = !!privs[key];
                }
            });

            openModal('modal-privileges');
        } else {
            showToast(data.message || 'Failed to load user info', 'error');
        }
    });
}

function submitPrivilegesForm(e) {
    e.preventDefault();
    const csrfToken = document.getElementById('csrf_token_val').value;
    const userId = document.getElementById('priv-target-user-id').value;

    const privKeys = [
        'can_approve_users', 'can_block_users', 'can_update_info', 'can_manage_roles', 'can_create_accounts',
        'can_delete_users', 'can_manage_requests', 'can_give_privileges',
        'can_view_reports', 'can_export_logs',
        'can_manage_classes', 'can_manage_bookings', 'can_manage_metrics'
    ];

    const privileges = {};
    privKeys.forEach(key => {
        const el = document.getElementById('priv_' + key);
        if (el) {
            privileges[key] = el.checked;
        }
    });

    fetch(getAdminApiUrl(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'grant_privileges',
            user_id: userId,
            privileges: privileges,
            csrf_token: csrfToken
        })
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            showToast(data.message, 'success');
            closeModal('modal-privileges');
            setTimeout(() => window.location.reload(), 800);
        } else {
            showToast(data.message, 'error');
        }
    });
}

/* ==========================================================================
   SUPERADMIN PRIVILEGES STUDIO (privileges.php)
   ========================================================================== */

const ALL_PRIVILEGE_KEYS = [
    'can_approve_users', 'can_block_users', 'can_update_info', 'can_manage_roles', 'can_create_accounts',
    'can_delete_users', 'can_manage_requests', 'can_give_privileges',
    'can_view_reports', 'can_export_logs',
    'can_manage_classes', 'can_manage_bookings', 'can_manage_metrics'
];

const PRIVILEGE_PRESETS = {
    full_delegate: [
        'can_approve_users', 'can_block_users', 'can_update_info', 'can_manage_roles', 'can_create_accounts',
        'can_delete_users', 'can_manage_requests', 'can_give_privileges',
        'can_view_reports', 'can_export_logs',
        'can_manage_classes', 'can_manage_bookings', 'can_manage_metrics'
    ],
    senior_admin: [
        'can_approve_users', 'can_block_users', 'can_update_info', 'can_manage_requests',
        'can_view_reports', 'can_export_logs', 'can_manage_classes', 'can_manage_bookings'
    ],
    user_manager: [
        'can_approve_users', 'can_block_users', 'can_update_info', 'can_manage_roles', 'can_create_accounts'
    ],
    audit_officer: [
        'can_view_reports', 'can_export_logs', 'can_manage_requests'
    ],
    gym_manager: [
        'can_manage_classes', 'can_manage_bookings', 'can_manage_metrics', 'can_approve_users'
    ],
    standard_staff: [
        'can_approve_users', 'can_view_reports'
    ]
};

function onPrivilegeUserSelected(userId) {
    const selectEl = document.getElementById('privilege-user-select');
    const displayCard = document.getElementById('target-user-profile-display');
    const detailsBox = document.getElementById('active-profile-details');
    const submitBtn = document.getElementById('btn-save-privileges-submit');
    const targetHiddenInput = document.getElementById('studio-target-user-id');
    const superadminNotice = document.getElementById('superadmin-notice-banner');

    if (!userId) {
        if (displayCard) displayCard.classList.add('empty-state');
        if (detailsBox) detailsBox.classList.add('hidden');
        if (submitBtn) submitBtn.disabled = true;
        if (targetHiddenInput) targetHiddenInput.value = '';
        revokeAllPrivileges();
        return;
    }

    const selectedOption = selectEl.options[selectEl.selectedIndex];
    if (!selectedOption) return;

    const role = selectedOption.getAttribute('data-role');
    const status = selectedOption.getAttribute('data-status');
    const name = selectedOption.getAttribute('data-name');
    const username = selectedOption.getAttribute('data-username');
    const email = selectedOption.getAttribute('data-email');
    const privsRaw = selectedOption.getAttribute('data-privileges');

    if (displayCard) displayCard.classList.remove('empty-state');
    if (detailsBox) detailsBox.classList.remove('hidden');

    document.getElementById('profile-fullname').innerText = name;
    document.getElementById('profile-username').innerText = `@${username}`;
    document.getElementById('profile-id-number').innerText = userId;
    document.getElementById('profile-email').innerText = email;

    // Role badge
    const roleBadge = document.getElementById('profile-role-badge');
    if (role === 'superadmin') {
        roleBadge.innerHTML = '<span class="badge badge-superadmin"><i class="fas fa-crown"></i> Super Admin</span>';
        if (superadminNotice) superadminNotice.classList.remove('hidden');
    } else if (role === 'admin') {
        roleBadge.innerHTML = '<span class="badge badge-admin"><i class="fas fa-shield-alt"></i> Admin</span>';
        if (superadminNotice) superadminNotice.classList.add('hidden');
    } else {
        roleBadge.innerHTML = '<span class="badge badge-user"><i class="fas fa-user"></i> Member</span>';
        if (superadminNotice) superadminNotice.classList.add('hidden');
    }

    // Status badge
    const statusBadge = document.getElementById('profile-status-badge');
    if (status === 'approved') {
        statusBadge.innerHTML = '<span class="badge badge-approved"><i class="fas fa-check-circle"></i> Active</span>';
    } else if (status === 'pending') {
        statusBadge.innerHTML = '<span class="badge badge-pending"><i class="fas fa-clock"></i> Pending</span>';
    } else {
        statusBadge.innerHTML = '<span class="badge badge-blocked"><i class="fas fa-ban"></i> Blocked</span>';
    }

    if (targetHiddenInput) targetHiddenInput.value = userId;

    // Parse and apply privileges
    let privs = {};
    if (role === 'superadmin') {
        ALL_PRIVILEGE_KEYS.forEach(k => privs[k] = true);
    } else {
        try {
            privs = privsRaw ? (typeof privsRaw === 'object' ? privsRaw : JSON.parse(privsRaw)) : {};
        } catch (e) {
            privs = {};
        }
    }

    ALL_PRIVILEGE_KEYS.forEach(key => {
        const chk = document.getElementById('check_' + key);
        if (chk) {
            chk.checked = !!privs[key];
            updatePrivilegeUIState(key);
        }
    });

    if (submitBtn) {
        submitBtn.disabled = (role === 'superadmin');
    }

    updatePrivilegesStudioCounters();
}

function loadUserIntoStudio(userId) {
    const selectEl = document.getElementById('privilege-user-select');
    if (selectEl) {
        selectEl.value = userId;
        onPrivilegeUserSelected(userId);
        
        // Scroll to studio smoothly
        const studioEl = document.querySelector('.privilege-studio-layout');
        if (studioEl) {
            studioEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }
}

function updatePrivilegeUIState(privKey) {
    const chk = document.getElementById('check_' + privKey);
    const card = document.getElementById('card_' + privKey);
    const pill = document.getElementById('pill_' + privKey);

    if (chk && card) {
        if (chk.checked) {
            card.classList.add('checked');
            if (pill) {
                pill.innerText = 'Active';
                pill.className = 'priv-status-pill';
            }
        } else {
            card.classList.remove('checked');
            if (pill) {
                pill.innerText = 'Inactive';
                pill.className = 'priv-status-pill';
            }
        }
    }
    updatePrivilegesStudioCounters();
}

function updatePrivilegesStudioCounters() {
    let activeCount = 0;
    ALL_PRIVILEGE_KEYS.forEach(key => {
        const chk = document.getElementById('check_' + key);
        if (chk && chk.checked) {
            activeCount++;
        }
    });

    const total = ALL_PRIVILEGE_KEYS.length;
    const counterEl = document.getElementById('active-privileges-counter');
    const barEl = document.getElementById('privilege-progress-bar');

    if (counterEl) {
        counterEl.innerText = `${activeCount} / ${total}`;
    }
    if (barEl) {
        const pct = Math.round((activeCount / total) * 100);
        barEl.style.width = `${pct}%`;
    }
}

function grantAllPrivileges() {
    ALL_PRIVILEGE_KEYS.forEach(key => {
        const chk = document.getElementById('check_' + key);
        if (chk) {
            chk.checked = true;
            updatePrivilegeUIState(key);
        }
    });
    showToast('All Superadmin privileges selected', 'success');
}

function revokeAllPrivileges() {
    ALL_PRIVILEGE_KEYS.forEach(key => {
        const chk = document.getElementById('check_' + key);
        if (chk) {
            chk.checked = false;
            updatePrivilegeUIState(key);
        }
    });
}

function toggleCategoryCheckboxes(catKey) {
    const container = document.querySelector(`.privilege-cards-grid[data-category="${catKey}"]`);
    if (!container) return;

    const checkboxes = container.querySelectorAll('input[type="checkbox"]');
    const allChecked = Array.from(checkboxes).every(c => c.checked);

    checkboxes.forEach(c => {
        c.checked = !allChecked;
        const key = c.getAttribute('data-priv-key');
        if (key) updatePrivilegeUIState(key);
    });
}

function applyPrivilegePreset(presetKey) {
    const selectEl = document.getElementById('privilege-user-select');
    if (!selectEl || !selectEl.value) {
        showToast('Please select a target account first before applying a preset', 'error');
        return;
    }

    const activeKeys = PRIVILEGE_PRESETS[presetKey] || [];
    ALL_PRIVILEGE_KEYS.forEach(key => {
        const chk = document.getElementById('check_' + key);
        if (chk) {
            chk.checked = activeKeys.includes(key);
            updatePrivilegeUIState(key);
        }
    });

    showToast(`Applied preset: ${presetKey.replace('_', ' ').toUpperCase()}`, 'success');
}

function resetCurrentPrivilegesForm() {
    const selectEl = document.getElementById('privilege-user-select');
    if (selectEl && selectEl.value) {
        onPrivilegeUserSelected(selectEl.value);
        showToast('Privilege form reset to current database settings', 'success');
    }
}

async function submitPrivilegesStudioForm(e) {
    e.preventDefault();
    const csrfToken = document.getElementById('csrf_token_val').value;
    const userId = document.getElementById('studio-target-user-id').value;
    const submitBtn = document.getElementById('btn-save-privileges-submit');

    if (!userId) {
        showToast('Please choose an account to configure', 'error');
        return;
    }

    const privileges = {};
    ALL_PRIVILEGE_KEYS.forEach(key => {
        const chk = document.getElementById('check_' + key);
        if (chk) {
            privileges[key] = chk.checked;
        }
    });

    const password = await askForSuperAdminPassword(
        'Confirm privilege changes',
        `Enter your Super Admin password to save the privileges for account ${userId}.`,
        'Confirm & Save',
        'fa-floppy-disk',
        'info'
    );
    if (password === null) return;
    if (password === '') {
        showToast('Please enter your password to save the privileges.', 'error');
        return;
    }

    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
    }

    fetch(getAdminApiUrl(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'grant_privileges',
            user_id: userId,
            privileges: privileges,
            password: password,
            csrf_token: csrfToken
        })
    })
    .then(res => res.json())
    .then(data => {
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.innerHTML = '<i class="fas fa-save"></i> Save Account Privileges';
        }
        if (data.success) {
            showToast(data.message, 'success');
            setTimeout(() => window.location.reload(), 900);
        } else {
            showToast(data.message, 'error');
        }
    })
    .catch(err => {
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.innerHTML = '<i class="fas fa-shield-alt"></i> Save Privileges';
        }
        showToast('Request failed: ' + err, 'error');
    });
}

function handleCardClick(privKey, event) {
    if (event && (event.target.tagName === 'INPUT' || event.target.closest('.switch'))) {
        return;
    }
    const chk = document.getElementById('check_' + privKey);
    if (chk) {
        chk.checked = !chk.checked;
        updatePrivilegeUIState(privKey);
    }
}

function filterStudioUserDropdown(query) {
    const selectEl = document.getElementById('privilege-user-select');
    if (!selectEl) return;

    const q = (query || '').toLowerCase().trim();
    const optgroups = selectEl.querySelectorAll('optgroup');
    let firstMatchValue = null;
    let totalMatches = 0;

    optgroups.forEach(group => {
        let groupHasMatch = false;
        const options = group.querySelectorAll('option');

        options.forEach(opt => {
            const val = (opt.value || '').toLowerCase();
            const text = (opt.textContent || '').toLowerCase();
            const name = (opt.getAttribute('data-name') || '').toLowerCase();
            const username = (opt.getAttribute('data-username') || '').toLowerCase();
            const email = (opt.getAttribute('data-email') || '').toLowerCase();

            const isMatch = !q || val.includes(q) || text.includes(q) || name.includes(q) || username.includes(q) || email.includes(q);

            if (isMatch) {
                opt.hidden = false;
                opt.disabled = false;
                opt.style.display = '';
                groupHasMatch = true;
                totalMatches++;
                if (!firstMatchValue && opt.value) {
                    firstMatchValue = opt.value;
                }
            } else {
                opt.hidden = true;
                opt.disabled = true;
                opt.style.display = 'none';
            }
        });

        group.style.display = groupHasMatch ? '' : 'none';
    });

    // If Enter key is pressed or user wants to auto-pick first match
    return { firstMatchValue, totalMatches };
}

// Add enter key support to studio search input
document.addEventListener('DOMContentLoaded', () => {
    const studioSearch = document.getElementById('studio-user-search');
    if (studioSearch) {
        studioSearch.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const res = filterStudioUserDropdown(studioSearch.value);
                if (res && res.firstMatchValue) {
                    const selectEl = document.getElementById('privilege-user-select');
                    if (selectEl) {
                        selectEl.value = res.firstMatchValue;
                        onPrivilegeUserSelected(res.firstMatchValue);
                        showToast('Loaded account: ' + selectEl.options[selectEl.selectedIndex].text, 'success');
                    }
                }
            }
        });
    }
});

function filterMatrixTable() {
    const searchInput = document.getElementById('matrix-search-input');
    const roleSelect = document.getElementById('matrix-filter-role');
    const tbody = document.getElementById('privileges-matrix-tbody');
    if (!tbody) return;

    const query = (searchInput ? searchInput.value : '').toLowerCase().trim();
    const role = (roleSelect ? roleSelect.value : '').toLowerCase();

    const rows = tbody.querySelectorAll('tr:not(.no-results-row)');
    let visibleCount = 0;

    rows.forEach(row => {
        const empId = (row.getAttribute('data-empid') || '').toLowerCase();
        const username = (row.getAttribute('data-username') || '').toLowerCase();
        const fullname = (row.getAttribute('data-fullname') || '').toLowerCase();
        const email = (row.getAttribute('data-email') || '').toLowerCase();
        const privs = (row.getAttribute('data-privs') || '').toLowerCase();
        const userRole = (row.getAttribute('data-role') || '').toLowerCase();

        const matchesQuery = !query || 
            empId.includes(query) || 
            username.includes(query) || 
            fullname.includes(query) || 
            email.includes(query) || 
            privs.includes(query);

        const matchesRole = !role || userRole === role;

        if (matchesQuery && matchesRole) {
            row.style.display = '';
            visibleCount++;
        } else {
            row.style.display = 'none';
        }
    });

    let emptyRow = tbody.querySelector('.no-results-row');
    if (visibleCount === 0) {
        if (!emptyRow) {
            emptyRow = document.createElement('tr');
            emptyRow.className = 'no-results-row';
            emptyRow.innerHTML = `
                <td colspan="6" style="text-align: center; padding: 35px 20px; color: #94a3b8;">
                    <i class="fas fa-search" style="font-size: 26px; margin-bottom: 10px; color: var(--accent, #ff5e00); opacity: 0.7; display: block;"></i>
                    <strong style="font-size: 15px; color: #fff; display: block; margin-bottom: 4px;">No matching accounts found</strong>
                    <span style="font-size: 13px;">Try adjusting your search query or role filter.</span>
                </td>
            `;
            tbody.appendChild(emptyRow);
        } else {
            emptyRow.style.display = '';
        }
    } else if (emptyRow) {
        emptyRow.style.display = 'none';
    }
}


// Administrator Delete Request Flow
function openDeleteRequestModal(userId, username) {
    document.getElementById('delreq-user-id').value = userId;
    document.getElementById('delreq-username').innerText = `${username} (ID: ${userId})`;
    document.getElementById('delreq-reason').value = '';
    openModal('modal-delete-request');
}

async function submitDeleteRequestForm(e) {
    e.preventDefault();
    const csrfToken = document.getElementById('csrf_token_val').value;
    const userId = document.getElementById('delreq-user-id').value;
    const reason = document.getElementById('delreq-reason').value;

    if (reason.trim() === '') {
        showToast('Reason for deletion is required', 'error');
        return;
    }
    const password = await askForSuperAdminPassword(
        'Confirm delete request',
        `Enter your password to send the request to delete account ${userId}. The Super Admin will review it.`,
        'Confirm & Send',
        'fa-paper-plane'
    );
    if (password === null) return;
    if (password === '') {
        showToast('Please enter your password to send the request.', 'error');
        return;
    }

    fetch(getAdminApiUrl(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'request_delete',
            user_id: userId,
            reason: reason,
            password: password,
            csrf_token: csrfToken
        })
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            showToast(data.message, 'success');
            closeModal('modal-delete-request');
            setTimeout(() => window.location.reload(), 800);
        } else {
            showToast(data.message, 'error');
        }
    });
}

// Super Admin Direct Delete
function openDirectDeleteModal(userId, username) {
    document.getElementById('direct-del-user-id').value = userId;
    document.getElementById('direct-del-username').innerText = `${username} (ID: ${userId})`;
    openModal('modal-direct-delete');
}

async function submitDirectDeleteForm(e) {
    e.preventDefault();
    const csrfToken = document.getElementById('csrf_token_val').value;
    const userId = document.getElementById('direct-del-user-id').value;

    const password = await askForSuperAdminPassword(
        'Confirm permanent deletion',
        `Enter your Super Admin password to delete account ${userId}. This cannot be undone.`
    );
    if (password === null) return;
    if (password === '') {
        showToast('Please enter your password to delete the account.', 'error');
        return;
    }

    fetch(getAdminApiUrl(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'delete_account',
            user_id: userId,
            password: password,
            csrf_token: csrfToken
        })
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            showToast(data.message, 'success');
            closeModal('modal-direct-delete');
            setTimeout(() => window.location.reload(), 800);
        } else {
            showToast(data.message, 'error');
        }
    })
    .catch(() => showToast('Network error. The account was not deleted, please try again.', 'error'));
}

// Super Admin Review Delete Request
function openReviewDeleteRequestModal(requestId) {
    const csrfToken = document.getElementById('csrf_token_val').value;

    fetch(getAdminApiUrl(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'get_delete_request_details',
            request_id: requestId,
            csrf_token: csrfToken
        })
    })
    .then(res => res.json())
    .then(data => {
        if (data.success && data.data) {
            const d = data.data;
            document.getElementById('review-req-id').value = d.id;
            document.getElementById('review-req-reason').innerText = d.reason;
            document.getElementById('review-req-by').innerText = `${d.requester_fname || ''} ${d.requester_lname || ''} (@${d.requester_username || d.requested_by})`;
            document.getElementById('review-req-date').innerText = d.requested_at;

            // Target user full info
            document.getElementById('review-target-name').innerText = `${d.first_name} ${d.middle_name || ''} ${d.last_name}`;
            document.getElementById('review-target-id').innerText = d.target_user_id;
            document.getElementById('review-target-username').innerText = d.username;
            document.getElementById('review-target-email').innerText = d.email;
            document.getElementById('review-target-role').innerText = d.role;
            document.getElementById('review-target-address').innerText = `${d.purok_street}, ${d.barangay}, ${d.city_municipality}, ${d.province}`;

            openModal('modal-review-delete-request');
        } else {
            showToast(data.message || 'Failed to load request details', 'error');
        }
    });
}

// Asks the signed-in Super Admin to re-enter their password; resolves with it, or null if cancelled
async function askForSuperAdminPassword(title, message, confirmLabel = 'Confirm & Delete', confirmIcon = 'fa-trash', tone = 'danger') {
    const field = document.createElement('div');
    field.className = 'bh-password-confirm';
    field.innerHTML = '<label for="bh-confirm-password">Your password <span class="required-mark" aria-hidden="true">*</span></label>';
    const input = document.createElement('input');
    input.type = 'password';
    input.id = 'bh-confirm-password';
    input.autocomplete = 'current-password';
    input.autofocus = true;
    field.append(input);
    // Enter confirms, like pressing the red button
    input.addEventListener('keydown', e => {
        if (e.key === 'Enter') {
            e.preventDefault();
            input.closest('dialog').querySelector('button[value="confirm"]').click();
        }
    });

    const choice = await showAdminDialog({
        tone: tone === 'danger' ? 'danger' : 'info',
        icon: 'fa-lock',
        title,
        message,
        content: [field],
        actions: [
            { label: 'Cancel', value: 'cancel', variant: 'secondary' },
            { label: confirmLabel, value: 'confirm', variant: tone === 'danger' ? 'danger' : 'primary', icon: confirmIcon }
        ]
    });
    return choice === 'confirm' ? input.value : null;
}

async function processDeleteRequest(decision) {
    const csrfToken = document.getElementById('csrf_token_val').value;
    const requestId = document.getElementById('review-req-id').value;

    const isApprove = decision === 'approve';
    const password = isApprove
        ? await askForSuperAdminPassword(
            'Confirm permanent deletion',
            'Enter your Super Admin password to delete this account. This cannot be undone.'
        )
        : await askForSuperAdminPassword(
            'Confirm rejection',
            'Enter your Super Admin password to reject this deletion request. The account will be kept.',
            'Confirm & Reject',
            'fa-times-circle',
            'warning'
        );
    if (password === null) return;
    if (password === '') {
        showToast(isApprove ? 'Please enter your password to delete the account.' : 'Please enter your password to reject the request.', 'error');
        return;
    }

    fetch(getAdminApiUrl(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'review_delete_request',
            request_id: requestId,
            decision: decision,
            password: password,
            csrf_token: csrfToken
        })
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            showToast(data.message, 'success');
            closeModal('modal-review-delete-request');
            setTimeout(() => window.location.reload(), 800);
        } else {
            showToast(data.message, 'error');
        }
    });
}

// Live validation for the Create Account form. Mirrors the server rules in
// Validation::validateUsername / validateName (the same rules as the Register form).
const CREATE_ACCOUNT_RULES = {
    'create-username': { label: 'Username', required: true, check: usernameErrors }
};

function emailErrors(value) {
    return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value.trim()) ? [] : ['Enter a valid email address, e.g. name@example.com'];
}

// Same rule as Validation::validateAge on the server: at least 18 years old
function birthdateErrors(value) {
    const birth = new Date(value + 'T00:00:00');
    if (isNaN(birth)) return ['Enter a valid date'];
    const today = new Date();
    if (birth > today) return ['Birthdate cannot be in the future'];
    let age = today.getFullYear() - birth.getFullYear();
    if (today < new Date(today.getFullYear(), birth.getMonth(), birth.getDate())) age--;
    return age < 18 ? ['Must be at least 18 years old'] : [];
}

function usernameErrors(value) {
    if (/\s/.test(value)) return ['Spaces are not allowed'];
    if (!/^[a-zA-Z0-9._@!#$*-]*$/.test(value)) return ['Only letters, numbers and . _ - @ ! # $ * are allowed'];
    if (value.length < 3 || value.length > 20) return ['Must be 3-20 characters long'];
    return [];
}

function nameErrors(value) {
    const errors = [];
    const trimmed = value.trim();
    if (/[^A-Za-z0-9\s]/.test(trimmed)) errors.push('Special characters are not allowed');
    if (/\d/.test(trimmed)) errors.push('Numbers are not allowed');
    if (/\s{2,}/.test(value)) errors.push('Double spaces are not allowed');
    if (/([a-z])\1\1/i.test(trimmed)) errors.push('Three identical letters in a row are not allowed');
    if (/^[A-Z\s]+$/.test(trimmed)) errors.push('All capital letters are not allowed');
    if (!/^[A-Z]/.test(trimmed)) errors.push('Must start with a capital letter');
    if (!errors.length && trimmed.split(/\s+/).some(word => !/^[A-Z][a-z]*$/.test(word))) {
        errors.push('Each word must start with a capital letter followed by lowercase letters');
    }
    return errors;
}

// Validates one field, marks it red (with the reasons underneath) or green, returns true when valid
function validateCreateField(id) {
    const input = document.getElementById(id);
    const rule = CREATE_ACCOUNT_RULES[id];
    if (!input || !rule) return true;

    const value = input.value;
    let errors = [];
    if (value.trim() === '') {
        if (rule.required) errors = [`${rule.label} is required`];
    } else {
        errors = rule.check(value);
    }

    const field = input.closest('.form-field');
    let msg = field.querySelector('.field-error-msg');
    if (!msg) {
        msg = document.createElement('div');
        msg.className = 'field-error-msg';
        field.appendChild(msg);
    }
    msg.innerHTML = errors.map(err => `<span><i class="fas fa-exclamation-circle"></i> ${escapeHtml(err)}</span>`).join('');
    msg.style.display = errors.length ? 'flex' : 'none';
    input.classList.toggle('is-invalid', errors.length > 0);
    input.classList.toggle('is-valid', errors.length === 0 && value.trim() !== '');

    return errors.length === 0;
}

document.addEventListener('DOMContentLoaded', () => {
    Object.keys(CREATE_ACCOUNT_RULES).forEach(id => {
        const input = document.getElementById(id);
        if (!input) return;
        input.addEventListener('input', () => validateCreateField(id));
        input.addEventListener('blur', () => validateCreateField(id));
    });
});

// Create Account wizard: one step on screen at a time; Next checks the step before moving on
let createStepIndex = 0;

function activeCreateSteps() {
    const role = document.getElementById('create-role')?.value;
    // Super Admins get every privilege automatically and users get none, so only Administrators pick privileges
    return [...document.querySelectorAll('#form-create-account .create-step')]
        .filter(step => step.dataset.step !== 'privileges' || role === 'admin');
}

function showCreateStep(index) {
    const steps = activeCreateSteps();
    createStepIndex = Math.max(0, Math.min(index, steps.length - 1));
    const current = steps[createStepIndex];

    document.querySelectorAll('#form-create-account .create-step').forEach(step => { step.hidden = step !== current; });
    document.querySelectorAll('#create-steps li').forEach(item => {
        const position = steps.findIndex(step => step.dataset.step === item.dataset.stepRef);
        item.hidden = position === -1;
        item.classList.toggle('is-current', position === createStepIndex);
        item.classList.toggle('is-done', position !== -1 && position < createStepIndex);
        if (position === createStepIndex) item.setAttribute('aria-current', 'step');
        else item.removeAttribute('aria-current');
    });

    const form = document.getElementById('form-create-account');
    const isFirst = createStepIndex === 0;
    const isLast = createStepIndex === steps.length - 1;
    form.querySelector('[data-create-cancel]').hidden = !isFirst;
    form.querySelector('[data-create-back]').hidden = isFirst;
    form.querySelector('[data-create-next]').hidden = isLast;
    form.querySelector('[data-create-submit]').hidden = !isLast;
    document.getElementById('create-step-count').textContent = `Step ${createStepIndex + 1} of ${steps.length}`;
}

function validateCreateStep(step) {
    const invalid = [...step.querySelectorAll('input[id], select[id]')]
        .filter(el => CREATE_ACCOUNT_RULES[el.id] ? !validateCreateField(el.id) : !el.checkValidity());
    if (invalid.length) {
        invalid[0].focus();
        return false;
    }
    return true;
}

// Changing step brings the step indicator to the top so the whole step and its buttons fit on screen
function goToCreateStep(index) {
    showCreateStep(index);
    document.getElementById('create-steps').scrollIntoView({ block: 'start' });
}

function showCreateStepFor(element) {
    const index = activeCreateSteps().indexOf(element?.closest('.create-step'));
    if (index !== -1) goToCreateStep(index);
}

function initCreateAccountWizard() {
    const form = document.getElementById('form-create-account');
    if (!form || !document.getElementById('create-steps')) return;

    const next = () => {
        if (!validateCreateStep(activeCreateSteps()[createStepIndex])) return;
        goToCreateStep(createStepIndex + 1);
        activeCreateSteps()[createStepIndex].querySelector('input:not([readonly]), select')?.focus({ preventScroll: true });
    };
    form.querySelector('[data-create-next]').addEventListener('click', next);
    form.querySelector('[data-create-back]').addEventListener('click', () => goToCreateStep(createStepIndex - 1));

    // Enter moves to the next step instead of submitting early (the address picker handles its own Enter)
    form.addEventListener('keydown', e => {
        if (e.key !== 'Enter' || e.defaultPrevented || e.target.tagName === 'TEXTAREA') return;
        if (createStepIndex < activeCreateSteps().length - 1) {
            e.preventDefault();
            next();
        }
    });

    // The role decides whether the Privileges step exists
    document.getElementById('create-role').addEventListener('change', () => showCreateStep(createStepIndex));
    showCreateStep(0);
}

document.addEventListener('DOMContentLoaded', initCreateAccountWizard);

function showAccountCreatedDialog(account, result) {

    const details = document.createElement('dl');
    details.className = 'bh-alert-details';
    [['Username', '@' + account.username], ['Role', account.role_label]].forEach(([term, value]) => {
        const dt = document.createElement('dt');
        dt.textContent = term;
        const dd = document.createElement('dd');
        dd.textContent = value;
        details.append(dt, dd);
    });

    const content = [createCopyField('Account ID', result.id_number), details];
    // The account has no email yet, so the Super Admin hands these sign-in details over
    content.push(
        createAlertNote('warning', 'fa-key', 'Give these sign-in details to the user',
            "Copy the Account ID and temporary password now. They won't be shown again. The user picks their own password the first time they sign in."),
        createCopyField('Temporary password', result.temp_password, 'secret')
    );
    if (result.self_demoted) {
        content.push(createAlertNote('danger', 'fa-user-lock', 'You will be signed out',
            'Only one Super Admin can be active at a time, so your account is now deactivated. The new Super Admin can hand access back to you.'));
    }

    const actions = result.self_demoted
        ? [{ label: 'Sign out', value: 'logout', variant: 'primary', icon: 'fa-right-from-bracket', autofocus: true }]
        : [
            { label: 'View accounts', value: 'accounts', variant: 'secondary' },
            { label: 'Create another', value: 'another', variant: 'primary', icon: 'fa-user-plus', autofocus: true }
        ];

    return showAdminDialog({
        tone: 'success',
        icon: 'fa-circle-check',
        title: 'Account created',
        message: `@${account.username}'s account is ready. They'll fill in their email, personal info and address the first time they sign in.`,
        content,
        actions,
        // A one-time password must not vanish on a stray Esc press
        dismissible: !result.temp_password && !result.self_demoted
    });
}

// Super Admin Create Account Form Submit
async function submitCreateAccountForm(e) {
    e.preventDefault();

    const invalidIds = Object.keys(CREATE_ACCOUNT_RULES).filter(id => !validateCreateField(id));
    if (invalidIds.length) {
        showToast('Please fix the fields marked in red before creating the account.', 'error');
        const firstInvalid = document.getElementById(invalidIds[0]);
        showCreateStepFor(firstInvalid);
        firstInvalid.focus();
        return;
    }

    const roleSelect = document.getElementById('create-role');
    if (roleSelect.value === 'superadmin') {
        const newUsername = document.getElementById('create-username').value.trim();
        const choice = await showAdminDialog({
            tone: 'warning',
            icon: 'fa-user-shield',
            title: 'Create a new Super Admin?',
            message: `@${newUsername} will become the active Super Admin. Your account will be deactivated and you'll be signed out. Only one Super Admin can be active at a time, so @${newUsername} can hand access back to you later.`,
            actions: [
                { label: 'Cancel', value: 'cancel', variant: 'secondary', autofocus: true },
                { label: 'Create and sign out', value: 'confirm', variant: 'danger' }
            ]
        });
        if (choice !== 'confirm') return;
    }

    const csrfToken = document.getElementById('csrf_token_val').value;

    const privKeys = [
        'can_approve_users', 'can_block_users', 'can_update_info', 'can_manage_roles', 'can_create_accounts',
        'can_delete_users', 'can_manage_requests', 'can_give_privileges',
        'can_view_reports', 'can_export_logs',
        'can_manage_classes', 'can_manage_bookings'
    ];

    const privileges = {};
    privKeys.forEach(k => {
        const el = document.getElementById('create_priv_' + k);
        if (el) {
            privileges[k] = el.checked;
        }
    });

    const payload = {
        action: 'create_account',
        csrf_token: csrfToken,
        username: document.getElementById('create-username').value,
        role: document.getElementById('create-role').value,
        status: document.getElementById('create-status').value,
        privileges: privileges
    };

    fetch(getAdminApiUrl(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    })
    .then(res => res.json())
    .then(async data => {
        if (data.success) {
            const roleLabel = roleSelect.options[roleSelect.selectedIndex].text;
            document.getElementById('form-create-account').reset();
            // The page reloads afterwards, so the new ID stays on screen until the admin dismisses it
            const choice = await showAccountCreatedDialog({ ...payload, role_label: roleLabel }, data);
            if (data.self_demoted) {
                window.location.href = 'logout.php';
            } else if (choice === 'accounts') {
                window.location.href = 'dashboard.php';
            } else {
                window.location.reload();
            }
        } else {
            showToast(data.message, 'error');
            // Server-only checks (taken username or email) point back to the step with that field
            const fieldId = /username/i.test(data.message) ? 'create-username'
                : null;
            if (fieldId) {
                showCreateStepFor(document.getElementById(fieldId));
                document.getElementById(fieldId).focus();
            }
        }
    });
}

// Accounts table Actions dropdown: place the popover under its button and close it after a choice
document.addEventListener('toggle', e => {
    const menu = e.target;
    if (!(menu instanceof HTMLElement) || !menu.classList.contains('actions-menu')) return;
    const trigger = document.querySelector(`[popovertarget="${menu.id}"]`);
    if (!trigger) return;
    const open = e.newState === 'open';
    trigger.classList.toggle('is-open', open);
    trigger.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (!open) return;
    const r = trigger.getBoundingClientRect();
    const w = menu.offsetWidth, h = menu.offsetHeight;
    const left = Math.max(8, Math.min(r.right - w, window.innerWidth - w - 8));
    const below = r.bottom + 6;
    const top = below + h > window.innerHeight - 8 ? Math.max(8, r.top - h - 6) : below;
    menu.style.left = `${left}px`;
    menu.style.top = `${top}px`;
}, true);
document.addEventListener('click', e => {
    const item = e.target.closest('.actions-menu .actions-item');
    if (item) item.closest('.actions-menu').hidePopover();
});
window.addEventListener('scroll', () => {
    document.querySelectorAll('.actions-menu:popover-open').forEach(m => m.hidePopover());
}, true);

// Edit User modal: live checks that mirror the server rules in update_user_info
const addressErrors = v => /[<>{}[\]$%^&*()+|~=`]/.test(v) ? ['Special characters like ( ) $ % * are not allowed'] : [];
const EDIT_USER_RULES = {
    'edit-username':   { label: 'Username', required: true, check: usernameErrors },
    'edit-firstname':  { label: 'First Name', check: nameErrors },
    'edit-middlename': { label: 'Middle Name', check: nameErrors },
    'edit-lastname':   { label: 'Last Name', check: nameErrors },
    'edit-email':      { label: 'Email', check: emailErrors },
    'edit-birthdate':  { label: 'Birthdate', check: birthdateErrors },
    'edit-purok':      { label: 'Purok / Street', check: addressErrors },
    'edit-barangay':   { label: 'Barangay', check: addressErrors },
    'edit-city':       { label: 'City / Municipality', check: addressErrors },
    'edit-province':   { label: 'Province', check: addressErrors },
    'edit-zip':        { label: 'Zip Code', check: v => !/^\d+$/.test(v.trim()) ? ['Numbers only'] : (v.trim().length < 4 || v.trim().length > 10 ? ['Must be 4-10 digits'] : []) }
};

function validateEditField(id) {
    const saved = CREATE_ACCOUNT_RULES[id];
    CREATE_ACCOUNT_RULES[id] = EDIT_USER_RULES[id];
    try { return validateCreateField(id); } finally {
        if (saved) CREATE_ACCOUNT_RULES[id] = saved; else delete CREATE_ACCOUNT_RULES[id];
    }
}

function validateEditForm() {
    let firstBad = null;
    Object.keys(EDIT_USER_RULES).forEach(id => {
        if (!validateEditField(id) && !firstBad) firstBad = document.getElementById(id);
    });
    if (firstBad) {
        firstBad.focus();
        showToast('Please fix the highlighted fields before saving.', 'error');
        return false;
    }
    return true;
}

function clearEditFieldMarks() {
    Object.keys(EDIT_USER_RULES).forEach(id => {
        const input = document.getElementById(id);
        if (!input) return;
        input.classList.remove('is-invalid', 'is-valid');
        const msg = input.closest('.form-field')?.querySelector('.field-error-msg');
        if (msg) msg.style.display = 'none';
    });
}

document.addEventListener('DOMContentLoaded', () => {
    Object.keys(EDIT_USER_RULES).forEach(id => {
        const input = document.getElementById(id);
        if (!input) return;
        input.addEventListener('input', () => validateEditField(id));
        input.addEventListener('blur', () => validateEditField(id));
    });
});
