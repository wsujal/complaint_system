/**
 * complaint_form.js — Complaint registration form
 *
 * Responsibilities:
 *   1. Client-side field validation before submit
 *   2. AJAX duplicate check on category + spot change
 *   3. File input preview (name + size display)
 *   4. Sync hidden campus_id / building_id fields for server
 *   5. Spot select enable/disable submit button guard
 *
 * Depends on: area_dropdown.js (loaded before this file in register.php)
 * Uses: jQuery (loaded in footer.php)
 *
 * Convention: camelCase functions, _prefixed for private helpers
 */

'use strict';

const DUP_API     = APP_CFG.baseUrl + 'api/check_duplicate.php';
const MIN_TITLE   = 10;
const MIN_DESC    = 20;
const MAX_FILE_KB = 2048;

// Debounce timer handle for duplicate check
let _dupTimer = null;

// ── Field references (set after DOM ready) ────────────────
let fTitle, fCatId, fAreaId, fExactLoc, fDesc, fProof;
let dupWarning, dupMsg, submitBtn;

// ── Validation helpers ────────────────────────────────────

function setInvalid(el, msg) {
    el.classList.add('is-invalid');
    el.classList.remove('is-valid');
    let fb = el.parentElement.querySelector('.invalid-feedback');
    if (!fb) {
        fb = document.createElement('div');
        fb.className = 'invalid-feedback';
        el.insertAdjacentElement('afterend', fb);
    }
    fb.textContent = msg;
}

function setValid(el) {
    el.classList.remove('is-invalid');
    el.classList.add('is-valid');
}

function clearState(el) {
    el.classList.remove('is-invalid', 'is-valid');
}

// ── Individual field validators ───────────────────────────

function validateTitle() {
    const val = fTitle.value.trim();
    if (val === '') {
        setInvalid(fTitle, 'Complaint title is required.'); return false;
    }
    if (val.length < MIN_TITLE) {
        setInvalid(fTitle, `Title must be at least ${MIN_TITLE} characters.`); return false;
    }
    if (val.length > 200) {
        setInvalid(fTitle, 'Title cannot exceed 200 characters.'); return false;
    }
    setValid(fTitle);
    return true;
}

function validateCategory() {
    if (!fCatId.value) {
        setInvalid(fCatId, 'Please select a fault category.'); return false;
    }
    setValid(fCatId);
    return true;
}

function validateSpot() {
    if (!fAreaId.value) {
        setInvalid(fAreaId, 'Please select Campus → Building → Spot.'); return false;
    }
    setValid(fAreaId);
    return true;
}

function validateExactLoc() {
    const val = fExactLoc.value.trim();
    if (val === '') {
        setInvalid(fExactLoc, 'Exact location detail is required.'); return false;
    }
    setValid(fExactLoc);
    return true;
}

function validateDesc() {
    const val = fDesc.value.trim();
    if (val === '') {
        setInvalid(fDesc, 'Description is required.'); return false;
    }
    if (val.length < MIN_DESC) {
        setInvalid(fDesc, `Description must be at least ${MIN_DESC} characters.`); return false;
    }
    setValid(fDesc);
    return true;
}

function validateFile() {
    if (!fProof.files || fProof.files.length === 0) {
        setInvalid(fProof, 'Complaint proof file is required.'); return false;
    }
    const file   = fProof.files[0];
    const sizeKb = Math.ceil(file.size / 1024);
    const allowed = ['image/jpeg', 'image/png', 'application/pdf'];

    if (!allowed.includes(file.type)) {
        setInvalid(fProof, 'Only JPG, PNG or PDF files are allowed.'); return false;
    }
    if (sizeKb > MAX_FILE_KB) {
        setInvalid(fProof, `File is ${sizeKb} KB — max allowed is ${MAX_FILE_KB} KB.`); return false;
    }
    setValid(fProof);
    return true;
}

// ── File preview ──────────────────────────────────────────

function showFilePreview(file) {
    const preview  = document.getElementById('filePreview');
    const nameSpan = document.getElementById('fileName');
    const sizeSpan = document.getElementById('fileSize');

    if (!preview) return;

    const kb = Math.ceil(file.size / 1024);
    nameSpan.textContent = file.name;
    sizeSpan.textContent = kb >= 1024
        ? (kb / 1024).toFixed(1) + ' MB'
        : kb + ' KB';
    preview.classList.remove('d-none');
}

// ── Duplicate AJAX check ──────────────────────────────────

/**
 * Fires after category or spot changes.
 * Debounced 400ms — avoids hammering API on rapid changes.
 */
function triggerDupCheck() {
    clearTimeout(_dupTimer);

    const catId  = fCatId.value;
    const areaId = fAreaId.value;

    // Need both values to check
    if (!catId || !areaId) {
        hideDupWarning();
        return;
    }

    _dupTimer = setTimeout(() => {
        $.getJSON(DUP_API, { cat_id: catId, area_id: areaId })
            .then(res => {
                if (!res.ok) return;

                if (res.duplicate) {
                    showDupWarning(
                        `Complaint <strong>${res.code}</strong> for the same fault ` +
                        `at this location is already <strong>${res.status}</strong> ` +
                        `(filed ${res.filed_ago}).`
                    );
                } else {
                    hideDupWarning();
                }
            })
            .catch(() => hideDupWarning());  // Fail silently — don't block submission
    }, 400);
}

function showDupWarning(html) {
    dupMsg.innerHTML     = html + ' ';
    dupWarning.classList.remove('d-none');
}

function hideDupWarning() {
    dupWarning.classList.add('d-none');
    dupMsg.innerHTML = '';
}

// ── Sync hidden campus/building fields ────────────────────
// area_dropdown.js manages the visible selects;
// we mirror their values into hidden inputs for server POST.

function syncHiddenFields() {
    const campusSel   = document.getElementById('sel_campus');
    const buildingSel = document.getElementById('sel_building');
    const campusHid   = document.getElementById('campus_id');
    const buildingHid = document.getElementById('building_id');

    if (campusSel   && campusHid)   campusHid.value   = campusSel.value   || '';
    if (buildingSel && buildingHid) buildingHid.value = buildingSel.value || '';
}

// ── Full form validation on submit ────────────────────────

function validateAll() {
    const results = [
        validateTitle(),
        validateCategory(),
        validateSpot(),
        validateExactLoc(),
        validateDesc(),
        validateFile(),
    ];
    return results.every(Boolean);
}

// ── Boot ──────────────────────────────────────────────────

$(function () {
    // Cache references
    fTitle      = document.getElementById('title');
    fCatId      = document.getElementById('cat_id');
    fAreaId     = document.getElementById('sel_spot');
    fExactLoc   = document.getElementById('exact_loc');
    fDesc       = document.getElementById('description');
    fProof      = document.getElementById('proof');
    dupWarning  = document.getElementById('dupWarning');
    dupMsg      = document.getElementById('dupMsg');
    submitBtn   = document.getElementById('submitBtn');

    if (!fTitle) return;  // Not on complaint form page

    // ── Live validation on blur ───────────────────────────
    fTitle.addEventListener('blur',    validateTitle);
    fCatId.addEventListener('change',  validateCategory);
    fExactLoc.addEventListener('blur', validateExactLoc);
    fDesc.addEventListener('blur',     validateDesc);
    fProof.addEventListener('change',  () => {
        if (fProof.files.length > 0) {
            showFilePreview(fProof.files[0]);
            validateFile();
        }
    });

    // ── Duplicate check triggers ──────────────────────────
    fCatId.addEventListener('change', () => {
        syncHiddenFields();
        triggerDupCheck();
    });

    // area_dropdown.js fires a native 'change' on sel_spot
    // after populating it — we hook into that
    fAreaId.addEventListener('change', () => {
        syncHiddenFields();
        triggerDupCheck();
    });

    // ── Sync hidden fields when campus/building change too ─
    const campusSel   = document.getElementById('sel_campus');
    const buildingSel = document.getElementById('sel_building');

    campusSel?.addEventListener('change',   syncHiddenFields);
    buildingSel?.addEventListener('change', syncHiddenFields);

    // ── Clear is-invalid on input ─────────────────────────
    [fTitle, fExactLoc, fDesc].forEach(el => {
        el.addEventListener('input', () => clearState(el));
    });

    // ── Submit guard ──────────────────────────────────────
    document.getElementById('cmpltFrm').addEventListener('submit', function (e) {
        syncHiddenFields();

        // Enable spot select before submit so value is included in POST
        // (disabled selects are not submitted by the browser)
        if (fAreaId.disabled) fAreaId.disabled = false;

        if (!validateAll()) {
            e.preventDefault();
            // Scroll to first error
            const firstErr = document.querySelector('.is-invalid');
            if (firstErr) firstErr.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    });
});
