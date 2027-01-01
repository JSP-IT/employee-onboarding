// Progressive enhancements. Every page works without JavaScript.

// Ask for confirmation before submitting forms marked with data-confirm (deleting, archiving, reopening).
document.addEventListener('submit', (event) => {
    const message = event.target instanceof HTMLFormElement ? event.target.dataset.confirm : undefined;
    if (message && !window.confirm(message)) {
        event.preventDefault();
    }
});

// After a form that returns to a part of the page (#workspace-result), move the focus there, so that screen readers
// read what happened. Only elements marked with data-focus-target take the focus.
const focusTarget = window.location.hash ? document.getElementById(window.location.hash.slice(1)) : null;
if (focusTarget && focusTarget.hasAttribute('data-focus-target') && focusTarget.textContent.trim() !== '') {
    focusTarget.focus();
}

// Show only the fields that apply to the selected option: <div data-show-when="renewal_type" data-show-values="automatic manual">.
function updateConditionalFields() {
    document.querySelectorAll('[data-show-when]').forEach((element) => {
        const name = element.dataset.showWhen;
        const control = document.querySelector(`select[name="${name}"], input[name="${name}"]:checked`);
        if (!control) {
            return;
        }
        const values = (element.dataset.showValues || '').split(' ');
        const visible = values.includes(control.value);
        element.hidden = !visible;
        element.querySelectorAll('input, select, textarea').forEach((input) => {
            input.disabled = !visible;
        });
    });
}

document.addEventListener('change', (event) => {
    if (event.target instanceof HTMLSelectElement || event.target instanceof HTMLInputElement) {
        updateConditionalFields();
    }
});
updateConditionalFields();

// How many new people of Staff Manager have no plan, on the front page of supervisors. Without an answer nothing shows.
const newcomers = document.querySelector('[data-newcomers]');
if (newcomers) {
    fetch(newcomers.dataset.newcomers, { headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(8000) })
        .then((response) => (response.status === 200 ? response.json() : null))
        .then((answer) => {
            if (answer && typeof answer.text === 'string') {
                newcomers.querySelector('[data-newcomers-text]').textContent = answer.text;
                newcomers.hidden = false;
            }
        })
        .catch(() => {});
}

// The suite bar of Business Suite: the bell with the unread notifications and the administrators' messages.
// After the page has appeared it asks GET /suite-bar (3 seconds at most), then again every five minutes while the tab
// is visible. Without an answer nothing shows: the link back to the dashboard stays as it is.
const SUITE_BAR_TIMEOUT = 3000;
const SUITE_BAR_REFRESH = 5 * 60 * 1000;

// Whether the person has already done something on the page: typed, chosen, or gone on to another page. A field that
// differs from what the server sent counts too: typed before this script started, or put back by the browser.
let pageTouched = false;
const touchPage = () => {
    pageTouched = true;
};
['input', 'change', 'submit'].forEach((type) => document.addEventListener(type, touchPage, true));
window.addEventListener('beforeunload', touchPage);

function fieldsChanged() {
    return [...document.querySelectorAll('input:not([type="hidden"]), textarea, select')].some((field) => {
        if (field instanceof HTMLSelectElement) {
            const options = [...field.options];
            return options.some((option) => option.defaultSelected) && options.some((option) => option.selected !== option.defaultSelected);
        }
        return field.type === 'checkbox' || field.type === 'radio' ? field.checked !== field.defaultChecked : field.value !== field.defaultValue;
    });
}

// The language chosen in the suite (the server has already saved it for the person). A page in another language is loaded
// again: only after the first answer, once for each page, and never when that would lose something. Otherwise the next
// page is in the new language.
function followLanguage(language, mayReload) {
    if (language !== 'fi' && language !== 'en') {
        return;
    }
    const key = `suite-language:${window.location.pathname}${window.location.search}`;
    try {
        if (language === document.documentElement.lang) {
            window.sessionStorage.removeItem(key);
        } else if (mayReload && !pageTouched && !fieldsChanged() && window.sessionStorage.getItem(key) === null) {
            window.sessionStorage.setItem(key, language);
            window.location.reload();
        }
    } catch {
        // Without the storage nothing would stop a loop, so the page stays.
    }
}

function startSuiteBar(bar) {
    const bell = document.querySelector('[data-suite-bell]');
    const badge = document.querySelector('[data-suite-bell-badge]');
    const count = document.querySelector('[data-suite-bell-count]');
    const countText = document.querySelector('[data-suite-bell-text]');
    const live = document.querySelector('[data-suite-bell-live]');
    const dismissed = new Set();
    let shownUnread = null;
    let mayReload = 'followLanguage' in bar.dataset;

    const webAddress = (value) => {
        if (typeof value !== 'string') {
            return null;
        }
        try {
            const url = new URL(value);
            return url.protocol === 'https:' || url.protocol === 'http:' ? url.href : null;
        } catch {
            return null;
        }
    };

    const hide = () => {
        if (bell) {
            bell.hidden = true;
        }
        if (badge) {
            badge.hidden = true;
        }
        bar.replaceChildren();
        bar.hidden = true;
    };

    const dismiss = (id, banner) => {
        dismissed.add(id);
        banner.remove();
        bar.hidden = bar.childElementCount === 0;
        fetch(`${bar.dataset.dismissUrl}/${id}/dismiss`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': bar.dataset.csrf || '' },
        }).catch(() => {});
        const main = document.getElementById('main');
        if (main) {
            main.setAttribute('tabindex', '-1');
            main.focus();
        }
    };

    const banner = (message) => {
        const element = document.createElement('div');
        element.className = `alert suite-banner ${message.severity === 'warning' ? 'alert-warning' : 'alert-info'}`;
        element.dataset.suiteMessage = String(message.id);
        const text = document.createElement('p');
        const severity = document.createElement('strong');
        severity.textContent = `${message.severity === 'warning' ? bar.dataset.labelWarning : bar.dataset.labelInfo}: `;
        text.append(severity, document.createTextNode(message.text));
        element.append(text);
        const link = webAddress(message.link);
        if (link) {
            const more = document.createElement('a');
            more.href = link;
            more.textContent = bar.dataset.readMore || '';
            element.append(more);
        }
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-secondary btn-sm';
        button.textContent = bar.dataset.dismiss || '';
        button.addEventListener('click', () => dismiss(message.id, element));
        element.append(button);
        return element;
    };

    const show = (data) => {
        if (!data || typeof data.unread !== 'number' || data.unread < 0 || typeof data.unreadText !== 'string' || !Array.isArray(data.messages)) {
            hide();
            return;
        }
        if (bell) {
            const panel = webAddress(data.panelUrl);
            if (panel) {
                bell.href = panel;
            }
            bell.hidden = false;
        }
        if (badge && count && countText) {
            count.textContent = data.unread > 99 ? '99+' : String(data.unread);
            countText.textContent = data.unreadText;
            badge.hidden = data.unread === 0;
        }
        if (live && shownUnread !== null && data.unread > shownUnread) {
            live.textContent = data.unreadText;
        }
        shownUnread = data.unread;

        // Banners that are already there stay, so that focus in them is not lost.
        const messages = data.messages.filter((m) => Number.isInteger(m.id) && typeof m.text === 'string' && !dismissed.has(m.id));
        const ids = new Set(messages.map((m) => String(m.id)));
        bar.querySelectorAll('[data-suite-message]').forEach((element) => {
            if (!ids.has(element.dataset.suiteMessage)) {
                element.remove();
            }
        });
        messages.forEach((message) => {
            if (!bar.querySelector(`[data-suite-message="${message.id}"]`)) {
                bar.append(banner(message));
            }
        });
        bar.hidden = bar.childElementCount === 0;
    };

    const load = async () => {
        const controller = new AbortController();
        const timer = window.setTimeout(() => controller.abort(), SUITE_BAR_TIMEOUT);
        try {
            const response = await fetch(bar.dataset.url, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            const data = response.status === 200 ? await response.json() : null;
            show(data);
            followLanguage(data?.language, mayReload);
        } catch {
            hide();
        } finally {
            window.clearTimeout(timer);
            mayReload = false;
        }
    };

    load();
    window.setInterval(() => {
        if (!document.hidden) {
            load();
        }
    }, SUITE_BAR_REFRESH);
}

const suiteBar = document.querySelector('[data-suite-bar]');
if (suiteBar) {
    if (document.readyState === 'complete') {
        startSuiteBar(suiteBar);
    } else {
        window.addEventListener('load', () => startSuiteBar(suiteBar), { once: true });
    }
}
