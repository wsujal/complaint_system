/**
 * main.js — EL-Complaint Tracker
 * Global JS utilities. AJAX/jQuery features added per-phase.
 * Convention: camelCase functions, UPPER_SNAKE for config constants
 */

'use strict';

/* ── App config (mirrors PHP constants for JS use) ─────── */
const APP_CFG = {
    baseUrl:     document.querySelector('meta[name="base-url"]')?.content ?? '/',
    csrfToken:   document.querySelector('meta[name="csrf-token"]')?.content ?? '',
};

/* ── DOM ready shorthand ────────────────────────────────── */
const onReady = (fn) => {
    if (document.readyState !== 'loading') fn();
    else document.addEventListener('DOMContentLoaded', fn);
};

/* ── Flash message auto-dismiss ─────────────────────────── */
const initAlertDismiss = () => {
    document.querySelectorAll('.alert[data-auto-dismiss]').forEach(el => {
        const delay = parseInt(el.dataset.autoDismiss, 10) || 4000;
        setTimeout(() => {
            el.style.transition = 'opacity .4s';
            el.style.opacity = '0';
            setTimeout(() => el.remove(), 400);
        }, delay);
    });
};

/* ── Active sidebar link highlighter ───────────────────── */
const initSidebarActive = () => {
    const path = window.location.pathname;
    document.querySelectorAll('.sidebar__link').forEach(link => {
        if (link.getAttribute('href') && path.endsWith(link.getAttribute('href'))) {
            link.classList.add('active');
        }
    });
};

/* ── Confirm dialog for destructive actions ─────────────── */
const initConfirmBtns = () => {
    document.querySelectorAll('[data-confirm]').forEach(el => {
        el.addEventListener('click', (e) => {
            const msg = el.dataset.confirm || 'Are you sure?';
            if (!window.confirm(msg)) e.preventDefault();
        });
    });
};

/* ── Character counter for textareas ────────────────────── */
const initCharCount = () => {
    document.querySelectorAll('textarea[maxlength]').forEach(ta => {
        const max  = parseInt(ta.getAttribute('maxlength'), 10);
        const ctr  = document.createElement('small');
        ctr.className = 'text-muted d-block text-end mt-1';
        ctr.textContent = `0 / ${max}`;
        ta.insertAdjacentElement('afterend', ctr);
        ta.addEventListener('input', () => {
            ctr.textContent = `${ta.value.length} / ${max}`;
        });
    });
};

/* ── Bootstrap tooltip init ─────────────────────────────── */
const initTooltips = () => {
    const els = document.querySelectorAll('[data-bs-toggle="tooltip"]');
    els.forEach(el => new bootstrap.Tooltip(el));
};

/* ── Boot ───────────────────────────────────────────────── */
onReady(() => {
    initAlertDismiss();
    initSidebarActive();
    initConfirmBtns();
    initCharCount();
    initTooltips();
});
