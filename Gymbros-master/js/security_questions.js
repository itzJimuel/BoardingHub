/**
 * Security question pickers: a question chosen in one dropdown is disabled in
 * the others, so the three questions are always different.
 */
document.addEventListener('DOMContentLoaded', () => {
    const selects = [...document.querySelectorAll('select[name^="security_question"]')];
    if (selects.length < 2) return;

    const syncChoices = () => {
        const chosen = selects.map(select => select.value);
        selects.forEach((select, index) => {
            [...select.options].forEach(option => {
                if (!option.value) return;
                option.disabled = chosen.some((value, other) => other !== index && value === option.value);
            });
        });
    };

    selects.forEach(select => select.addEventListener('change', syncChoices));
    syncChoices();
});
