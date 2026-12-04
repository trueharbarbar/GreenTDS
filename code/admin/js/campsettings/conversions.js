function conversionStatusRows() {
    return Array.from(document.querySelectorAll('#conversion-status-rows [data-status-row]'));
}

function conversionStatusNames() {
    return conversionStatusRows()
        .map((row) => row.querySelector('.conversion-status-name-input')?.value.trim() || '')
        .filter(Boolean);
}

function reindexConversionStatuses() {
    conversionStatusRows().forEach((row, index) => {
        const name = row.querySelector('.conversion-status-name-input');
        const aliases = row.querySelector('input[name*="[aliases]"]');
        if (name) name.name = `conversions.statuses[${index}][name]`;
        if (aliases) aliases.name = `conversions.statuses[${index}][aliases]`;
        const repeatOf = row.querySelector('.conversion-status-repeat-of');
        const repeatNumber = row.querySelector('.conversion-status-repeat-number');
        const repeatLater = row.querySelector('.conversion-status-repeat-later input');
        row.querySelectorAll('[data-flag-value]').forEach((input) => {
            input.name = `conversions.statuses[${index}][${input.dataset.flagValue}]`;
        });
        const perClick = row.querySelector('.conversion-status-per-click');
        if (perClick) perClick.name = `conversions.statuses[${index}][per_click]`;
        if (repeatOf) repeatOf.name = `conversions.statuses[${index}][repeat][of]`;
        if (repeatNumber) repeatNumber.name = `conversions.statuses[${index}][repeat][number]`;
        if (repeatLater) repeatLater.name = `conversions.statuses[${index}][repeat][and_later]`;
    });
}

// Repeat statuses (Dep2 = 2nd Dep): a row may repeat any status that is not itself
// a repeat status. Options follow the names typed in the catalog.
function refreshConversionRepeatControls() {
    const rows = conversionStatusRows();
    const repeatNames = new Set(rows
        .filter((row) => row.querySelector('.conversion-status-repeat-of')?.value)
        .map((row) => (row.querySelector('.conversion-status-name-input')?.value.trim() || '').toLowerCase()));
    const baseNames = conversionStatusNames().filter((name) => !repeatNames.has(name.toLowerCase()));
    rows.forEach((row) => {
        const select = row.querySelector('.conversion-status-repeat-of');
        if (!select) return;
        const own = (row.querySelector('.conversion-status-name-input')?.value.trim() || '').toLowerCase();
        const current = select.value;
        const options = baseNames.filter((name) => name.toLowerCase() !== own);
        if (current && !options.some((name) => name.toLowerCase() === current.toLowerCase())) options.push(current);
        select.innerHTML = '<option value="">—</option>' + options
            .map((name) => `<option value="${escapeConversionHtml(name)}">${escapeConversionHtml(name)}</option>`)
            .join('');
        select.value = options.find((name) => name.toLowerCase() === current.toLowerCase()) || '';
        const enabled = select.value !== '';
        row.querySelectorAll('.conversion-status-repeat-number, .conversion-status-repeat-later input').forEach((input) => {
            input.disabled = !enabled;
        });
        row.classList.toggle('conversion-status-row-repeat', enabled);
    });
}

function refreshConversionStatusSelects() {
    const names = conversionStatusNames();
    document.querySelectorAll('.conversion-status-select').forEach((select) => {
        const current = select.value;
        select.innerHTML = names.map((name) => `<option value="${escapeConversionHtml(name)}">${escapeConversionHtml(name)}</option>`).join('');
        select.value = names.includes(current) ? current : (names[0] || '');
    });
    window.campaignConversionStatuses = names;
}

function escapeConversionHtml(value) {
    return String(value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

function addConversionStatusRow() {
    const index = conversionStatusRows().length;
    const row = document.createElement('div');
    row.className = 'conversion-status-row conversion-status-row-new';
    row.dataset.statusRow = '';
    row.dataset.builtIn = '0';
    row.innerHTML = `
        <div class="conversion-status-identity">
            <div class="conversion-status-name"><input type="text" class="form-control conversion-status-name-input" name="conversions.statuses[${index}][name]" placeholder="Status name" required maxlength="64"></div>
            <span class="conversion-status-kind">Custom</span>
        </div>
        <label class="visually-hidden" for="conversion-status-aliases-${index}">Incoming aliases</label>
        <input id="conversion-status-aliases-${index}" type="text" class="form-control conversion-status-aliases" name="conversions.statuses[${index}][aliases]" placeholder="alias, another_alias">
        <select class="form-select conversion-status-per-click" name="conversions.statuses[${index}][per_click]" aria-label="Conversions per click">
            <option value="once">Once</option>
            <option value="paid_repeats" selected>Paid repeats</option>
            <option value="unlimited">Unlimited</option>
        </select>
        <div class="conversion-status-flags">
            <label title="Payout of this status counts as revenue. Turn off for deposit attempts and other informational events."><input type="checkbox" class="form-check-input conversion-status-revenue" data-flag="revenue" checked> Revenue</label>
            <label title="The status becomes the click's status. Turn off for informational events: they are recorded and counted but leave the click's status as it was."><input type="checkbox" class="form-check-input conversion-status-sets" data-flag="sets_click_status" checked> Click status</label>
            <input type="hidden" class="conversion-status-flag-value" data-flag-value="revenue" name="conversions.statuses[${index}][revenue]" value="true">
            <input type="hidden" class="conversion-status-flag-value" data-flag-value="sets_click_status" name="conversions.statuses[${index}][sets_click_status]" value="true">
        </div>
        <div class="conversion-status-repeat" data-status-repeat>
            <select class="form-select conversion-status-repeat-of" name="conversions.statuses[${index}][repeat][of]" aria-label="Repeat of base status"><option value="">—</option></select>
            <input type="number" class="form-control conversion-status-repeat-number" name="conversions.statuses[${index}][repeat][number]" min="2" max="1000" step="1" value="2" aria-label="Which conversion of the base status" title="Which conversion of the base status (2 = second)" disabled>
            <label class="conversion-status-repeat-later" title="Also use this status for every later conversion that has no own status"><input type="checkbox" class="form-check-input" name="conversions.statuses[${index}][repeat][and_later]" value="true" disabled> and later</label>
        </div>
        <div class="conversion-status-action"><button type="button" class="btn btn-sm remove-conversion-status" title="Delete custom status" aria-label="Delete custom status"><i class="bi bi-trash" aria-hidden="true"></i></button></div>`;
    document.getElementById('conversion-status-rows')?.appendChild(row);
    refreshConversionRepeatControls();
    row.querySelector('.conversion-status-name-input')?.focus();
}

async function removeConversionStatus(row) {
    const status = row.querySelector('.conversion-status-name-input')?.value.trim() || '';
    const campId = new URLSearchParams(window.location.search).get('campId');
    let usages = [];
    if (status && campId) {
        try {
            const response = await fetch(`conversionstatususage.php?campId=${encodeURIComponent(campId)}&status=${encodeURIComponent(status)}`);
            const payload = await response.json();
            usages = Array.isArray(payload.usages) ? payload.usages : [];
        } catch (error) {
            usages = ['Usage check failed; historical rows will still be preserved.'];
        }
    }
    const details = usages.length ? `\n\nUsed by:\n- ${usages.join('\n- ')}` : '';
    if (!window.confirm(`Delete custom status "${status || 'Unnamed'}"? Existing conversion history and saved references will not be removed.${details}`)) {
        return;
    }
    row.remove();
    reindexConversionStatuses();
    refreshConversionStatusSelects();
    refreshConversionRepeatControls();
    if (typeof refreshFlowFilterBuilders === 'function') refreshFlowFilterBuilders();
}

document.getElementById('add-conversion-status')?.addEventListener('click', addConversionStatusRow);
document.getElementById('conversion-status-rows')?.addEventListener('click', (event) => {
    const button = event.target.closest('.remove-conversion-status');
    if (button) removeConversionStatus(button.closest('[data-status-row]'));
});
document.getElementById('conversion-status-rows')?.addEventListener('input', (event) => {
    if (event.target.matches('.conversion-status-name-input')) {
        refreshConversionStatusSelects();
        refreshConversionRepeatControls();
    }
});
document.getElementById('conversion-status-rows')?.addEventListener('change', (event) => {
    if (event.target.matches('[data-flag]')) {
        const hidden = event.target.closest('.conversion-status-flags')?.querySelector(`[data-flag-value="${event.target.dataset.flag}"]`);
        if (hidden) hidden.value = event.target.checked ? 'true' : 'false';
    }
    if (event.target.matches('.conversion-status-repeat-of')) refreshConversionRepeatControls();
});

const tidDedupToggle = document.getElementById('conversion-tid-dedup-toggle');
const tidParametersInput = document.getElementById('conversion-tid-parameters');
const postbackUrlExample = document.getElementById('postback-url-example');
const paidRepeatSelect = document.getElementById('conversion-repeat-mode');
const paidRepeatValue = document.getElementById('conversion-repeat-mode-value');

function getTransactionIdParameterNames() {
    if (!tidParametersInput) return [];
    const seen = new Set();
    return tidParametersInput.value
        .split(',')
        .map((name) => name.trim())
        .filter((name) => {
            const key = name.toLowerCase();
            if (name === '' || seen.has(key)) return false;
            seen.add(key);
            return true;
        });
}

function syncPostbackUrlExample() {
    if (!postbackUrlExample) return;
    const firstParameter = getTransactionIdParameterNames()[0] || 'tid';
    const validParameter = /^[A-Za-z_][A-Za-z0-9_-]{0,63}$/.test(firstParameter)
        ? firstParameter
        : 'tid';
    postbackUrlExample.value = `${postbackUrlExample.dataset.urlPrefix || ''}${validParameter}={transaction_id}`;
}

function normalizeTransactionIdParametersInput() {
    if (!tidParametersInput) return;
    tidParametersInput.value = getTransactionIdParameterNames().join(', ');
    syncPostbackUrlExample();
}

window.normalizeTransactionIdParametersInput = normalizeTransactionIdParametersInput;
tidParametersInput?.addEventListener('blur', normalizeTransactionIdParametersInput);
tidParametersInput?.addEventListener('input', syncPostbackUrlExample);

function syncPaidRepeatControl() {
    if (paidRepeatSelect) paidRepeatSelect.disabled = tidDedupToggle?.checked === true;
}
tidDedupToggle?.addEventListener('change', syncPaidRepeatControl);
paidRepeatSelect?.addEventListener('change', () => {
    if (paidRepeatValue) paidRepeatValue.value = paidRepeatSelect.value;
});
syncPaidRepeatControl();
syncPostbackUrlExample();

document.getElementById('copy-conversion-snippet')?.addEventListener('click', async () => {
    const snippet = document.getElementById('conversion-site-snippet')?.textContent || "gtdsConversion('Reg');";
    await navigator.clipboard.writeText(snippet);
});

refreshConversionStatusSelects();
refreshConversionRepeatControls();
