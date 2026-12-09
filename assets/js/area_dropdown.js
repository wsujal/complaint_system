/**
 * area_dropdown.js — Dependent area dropdowns via AJAX
 *
 * Wires up Campus → Building → Spot cascading selects.
 * Reads/writes cookie for saved area preference (COOKIE_AREA).
 *
 * Expects these select elements in the page:
 *   #sel_campus    (level 1)
 *   #sel_building  (level 2)
 *   #sel_spot      (level 3)
 *
 * Include this file only on pages that need area dropdowns.
 * footer.php $pageScript hook handles this automatically.
 *
 * Convention: camelCase for functions, SCREAMING_SNAKE for constants.
 */

'use strict';

const AREA_API      = APP_CFG.baseUrl + 'api/areas.php';
const COOKIE_NAME   = 'pref_area';
const COOKIE_DAYS   = 1;

// ── Cookie helpers ────────────────────────────────────────
function setCookie(name, value, days) {
    const exp = new Date(Date.now() + days * 864e5).toUTCString();
    document.cookie = `${name}=${encodeURIComponent(value)};expires=${exp};path=/;SameSite=Strict`;
}

function getCookie(name) {
    const match = document.cookie.split('; ').find(r => r.startsWith(name + '='));
    return match ? decodeURIComponent(match.split('=')[1]) : null;
}

// ── Dropdown helpers ──────────────────────────────────────

/**
 * Disable a select and show placeholder text.
 * @param {HTMLSelectElement} sel
 * @param {string} placeholder
 */
function lockSelect(sel, placeholder) {
    sel.innerHTML = `<option value="">${placeholder}</option>`;
    sel.disabled  = true;
}

/**
 * Populate a select from API response data array.
 * @param {HTMLSelectElement} sel
 * @param {Array}  data       — [{id, name}, ...]
 * @param {string} placeholder
 * @param {string|number} preselect — value to pre-select (optional)
 */
function fillSelect(sel, data, placeholder, preselect = null) {
    sel.innerHTML = `<option value="">${placeholder}</option>`;

    data.forEach(item => {
        const opt      = document.createElement('option');
        opt.value      = item.id;
        opt.textContent= item.name;
        if (String(item.id) === String(preselect)) opt.selected = true;
        sel.appendChild(opt);
    });

    sel.disabled = data.length === 0;
}

// ── Core fetch ────────────────────────────────────────────

/**
 * Fetch child areas from API.
 * Returns Promise<Array> — empty array on failure.
 *
 * @param {number} lvl
 * @param {number|null} parentId
 */
function fetchAreas(lvl, parentId = null) {
    let url = `${AREA_API}?lvl=${lvl}`;
    if (parentId) url += `&parent=${parentId}`;

    return $.getJSON(url)
        .then(res => res.ok ? res.data : [])
        .catch(() => []);
}

// ── Cascade chain ─────────────────────────────────────────

/**
 * Triggered when Campus changes.
 * Loads Buildings, then resets Spot.
 */
function onCampusChange() {
    const campusSel   = document.getElementById('sel_campus');
    const buildingSel = document.getElementById('sel_building');
    const spotSel     = document.getElementById('sel_spot');
    const campusId    = campusSel.value;

    // Reset downstream
    lockSelect(buildingSel, '— Select Building —');
    lockSelect(spotSel,     '— Select Spot —');

    if (!campusId) return;

    // Save campus preference to cookie
    setCookie(COOKIE_NAME, campusId, COOKIE_DAYS);

    // Show spinner in building select
    buildingSel.innerHTML = '<option>Loading…</option>';

    fetchAreas(2, campusId).then(data => {
        fillSelect(buildingSel, data, '— Select Building —');
        if (data.length === 0) {
            buildingSel.innerHTML = '<option value="">No buildings found</option>';
        }
    });
}

/**
 * Triggered when Building changes.
 * Loads Spots.
 */
function onBuildingChange() {
    const buildingSel = document.getElementById('sel_building');
    const spotSel     = document.getElementById('sel_spot');
    const buildingId  = buildingSel.value;

    lockSelect(spotSel, '— Select Spot —');

    if (!buildingId) return;

    spotSel.innerHTML = '<option>Loading…</option>';

    fetchAreas(3, buildingId).then(data => {
        fillSelect(spotSel, data, '— Select Spot —');
        if (data.length === 0) {
            spotSel.innerHTML = '<option value="">No spots found</option>';
        }
    });
}

// ── Cookie-based area pre-selection ──────────────────────

/**
 * On page load, check cookie for saved campus preference.
 * If found, pre-select campus and trigger cascade.
 */
function applyAreaCookie() {
    const savedCampusId = getCookie(COOKIE_NAME);
    if (!savedCampusId) return;

    const campusSel = document.getElementById('sel_campus');
    if (!campusSel) return;

    // Load campuses first, then pre-select
    fetchAreas(1).then(data => {
        fillSelect(campusSel, data, '— Select Campus —', savedCampusId);

        // Trigger building load if campus matched
        if (campusSel.value === savedCampusId) {
            onCampusChange();
        }
    });
}

// ── Initialise ────────────────────────────────────────────

$(function () {
    const campusSel   = document.getElementById('sel_campus');
    const buildingSel = document.getElementById('sel_building');

    if (!campusSel) return;  // Not on a page with area dropdowns

    campusSel.addEventListener('change',   onCampusChange);
    buildingSel.addEventListener('change', onBuildingChange);

    // Check if campuses are already server-rendered (edit page)
    // If sel_campus already has a value, trigger cascade without cookie
    if (campusSel.value) {
        onCampusChange();
    } else {
        // Apply cookie preference on fresh forms
        applyAreaCookie();
    }
});
