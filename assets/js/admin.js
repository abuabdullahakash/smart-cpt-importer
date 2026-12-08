/**
 * Smart CPT & JetEngine Importer - Interactive Drag & Drop Visual Controller
 */
(function($) {
    'use strict';

    // Global State
    let csvData = {
        fileToken: '',
        fileName: '',
        totalRows: 0,
        delimiter: ',',
        headers: [],
        previewRow: null,
        rowsSummary: []
    };

    let cptSchema = {
        postType: '',
        core: [],
        meta: [],
        repeaters: [],
        taxonomies: []
    };

    let fieldMapping = {};       // target_slug => csv_column
    let repeaterMapping = {};   // repeater_slug => { column: csv_col, sub_fields: {...} }

    let currentOffset = 0;
    let isRunning = false;
    let retryCount = 0;
    let failedRowIndices = [];
    let isRetryingFailed = false;
    let retryQueue = [];
    const MAX_RETRIES = 3;

    const CORE_FIELD_EXCLUSIONS = [
        'post_type', 'post_status', 'post_title', 'title', 'name',
        'post_name', 'slug', 'post_content', 'post_excerpt', 'post_date',
        'featured_image', 'thumbnail', 'id', 'id_number'
    ];

    // Stat Counters
    let countSuccess = 0;
    let countSkipped = 0;
    let countError = 0;

    // Selected pill for click-to-map alternative
    let activeSelectedPill = null;

    $(document).ready(function() {
        initDropZone();
        initPostTypeEvents();
        initCustomCategoryEvents();
        initMappingButtons();
        initImportControls();

        // Initial fetch of post type fields
        const initialPt = $('#target-post-type').val();
        if (initialPt) {
            fetchPostTypeSchema(initialPt);
        }
    });

    /**
     * Initialize File Drop Zone & Upload
     */
    function initDropZone() {
        const $dropZone = $('#csv-drop-zone');
        const $fileInput = $('#csv-file-input');

        $dropZone.on('click', function(e) {
            if (e.target !== $fileInput[0]) {
                $fileInput.trigger('click');
            }
        });

        $fileInput.on('change', function() {
            if (this.files && this.files.length > 0) {
                uploadCsvFile(this.files[0]);
                this.value = '';
            }
        });

        $dropZone.on('dragover dragenter', function(e) {
            e.preventDefault();
            e.stopPropagation();
            $dropZone.addClass('dragover');
        });

        $dropZone.on('dragleave dragend drop', function(e) {
            e.preventDefault();
            e.stopPropagation();
            $dropZone.removeClass('dragover');
        });

        $dropZone.on('drop', function(e) {
            const files = e.originalEvent.dataTransfer.files;
            if (files && files.length > 0) {
                uploadCsvFile(files[0]);
            }
        });
    }

    /**
     * Upload & Analyze CSV File via AJAX
     */
    function uploadCsvFile(file) {
        if (!file.name.toLowerCase().endsWith('.csv')) {
            alert('Please select a valid CSV file.');
            return;
        }

        if (csvData.fileToken) {
            $.post(smartCptImporter.ajax_url, {
                action: 'smart_cpt_cleanup',
                nonce: smartCptImporter.nonce,
                file_token: csvData.fileToken
            });
        }

        $('#selected-file-name').text(file.name);
        setStatusBadge('Analyzing...', 'running');
        addLog('info', smartCptImporter.strings.uploading + ' (' + file.name + ')');

        const formData = new FormData();
        formData.append('action', 'smart_cpt_upload_csv');
        formData.append('nonce', smartCptImporter.nonce);
        formData.append('csv_file', file);

        $.ajax({
            url: smartCptImporter.ajax_url,
            type: 'POST',
            data: formData,
            contentType: false,
            processData: false,
            success: function(response) {
                if (response.success && response.data) {
                    const data = response.data;
                    csvData.fileToken   = data.file_token;
                    csvData.fileName    = data.file_name;
                    csvData.totalRows   = data.total_rows;
                    csvData.delimiter   = data.delimiter;
                    csvData.headers     = data.headers;
                    csvData.previewRow  = data.preview_row;
                    csvData.rowsSummary = data.rows_summary || [];

                    // Reset State & Counters
                    currentOffset = 0;
                    failedRowIndices = [];
                    isRetryingFailed = false;
                    retryQueue = [];
                    fieldMapping = {};
                    resetCounters(csvData.totalRows);
                    $('#btn-retry-failed').hide();

                    // Auto-detect post_type from CSV if present
                    let targetPt = $('#target-post-type').val() || 'post';
                    if (csvData.previewRow && csvData.previewRow.post_type) {
                        const csvPt = String(csvData.previewRow.post_type).trim().toLowerCase().replace(/[^a-z0-9_-]/g, '');
                        if (csvPt) {
                            const hasPtOption = $('#target-post-type option').filter(function() {
                                return this.value === csvPt;
                            }).length > 0;
                            if (!hasPtOption) {
                                $('#target-post-type').append($('<option>', { value: csvPt, text: csvPt }));
                                addLog('info', 'Added & selected CPT "' + csvPt + '" from CSV.');
                            } else {
                                addLog('info', 'Auto-selected CPT "' + csvPt + '" from CSV.');
                            }
                            targetPt = csvPt;
                            $('#target-post-type').val(csvPt);
                        }
                    }

                    // Render columns & trigger schema fetch with auto-match
                    renderDraggableCsvColumns();
                    fetchPostTypeSchema(targetPt, true);

                    $('#btn-test-row').prop('disabled', false).show();
                    $('#btn-start-import')
                        .prop('disabled', false)
                        .show()
                        .html('<span class="dashicons dashicons-controls-play"></span> Start Import with Mapped Slugs');
                    setStatusBadge('Ready', '');
                    addLog('success', data.message);
                } else {
                    const msg = (response.data && response.data.message) ? response.data.message : smartCptImporter.strings.error;
                    setStatusBadge('Error', 'stopped');
                    addLog('error', msg);
                    alert(msg);
                }
            },
            error: function(xhr, status, error) {
                setStatusBadge('Upload Failed', 'stopped');
                addLog('error', 'AJAX Error: ' + error);
                alert('Upload failed: ' + error);
            }
        });
    }

    /**
     * Post Type Selection Change Listener
     */
    function initPostTypeEvents() {
        $('#target-post-type').on('change', function() {
            const pt = $(this).val();
            fetchPostTypeSchema(pt, true);
        });
    }

    /**
     * Custom Category / Taxonomy Events
     */
    function initCustomCategoryEvents() {
        $('#toggle-custom-category').on('change', function() {
            const isChecked = $(this).is(':checked');
            if (isChecked) {
                $('#custom-category-box').stop(true, true).slideDown(250);
                $('#auto-category-notice').stop(true, true).slideUp(200);

                // Clear taxonomy mappings so they don't conflict
                if (cptSchema.taxonomies && cptSchema.taxonomies.length > 0) {
                    cptSchema.taxonomies.forEach(function(tax) {
                        delete fieldMapping[tax.slug];
                    });
                }

                updateCategoryAccordionForOverride();
                renderTargetFieldsCanvas();
                renderDraggableCsvColumns();
                addLog('info', 'Custom category override enabled. Individual category mapping hidden.');
            } else {
                $('#custom-category-box').stop(true, true).slideUp(250);
                if (csvData.totalRows > 0) {
                    $('#auto-category-notice').stop(true, true).slideDown(200);
                }

                renderCategoryAccordion();
                renderTargetFieldsCanvas();
                renderDraggableCsvColumns();
                addLog('info', 'Custom category override disabled. Using CSV category mapping.');
            }
        });

        $('#select-custom-taxonomy').on('change', function() {
            populateCustomTermsDropdown($(this).val());
            if ($('#toggle-custom-category').is(':checked')) {
                updateCategoryAccordionForOverride();
            }
        });

        $('#select-custom-term').on('change', function() {
            const val = $(this).val();
            if (val === '__new__') {
                $('#input-custom-term').stop(true, true).slideDown(200).focus();
            } else {
                $('#input-custom-term').stop(true, true).slideUp(200);
            }
            if ($('#toggle-custom-category').is(':checked')) {
                updateCategoryAccordionForOverride();
            }
        });

        $('#input-custom-term').on('input', function() {
            if ($('#toggle-custom-category').is(':checked')) {
                updateCategoryAccordionForOverride();
            }
        });
    }

    /**
     * Populate Custom Taxonomies and Terms Dropdowns
     */
    function populateCustomTaxonomiesDropdown() {
        const $taxSelect = $('#select-custom-taxonomy').empty();
        const $termSelect = $('#select-custom-term').empty();

        if (!cptSchema.taxonomies || cptSchema.taxonomies.length === 0) {
            $taxSelect.append('<option value="">No taxonomies registered</option>');
            $termSelect.append('<option value="">No terms available</option>');
            return;
        }

        cptSchema.taxonomies.forEach(function(tax) {
            $taxSelect.append('<option value="' + escapeHtml(tax.slug) + '">' + escapeHtml(tax.label) + ' (' + escapeHtml(tax.slug) + ')</option>');
        });

        populateCustomTermsDropdown(cptSchema.taxonomies[0].slug);
    }

    function populateCustomTermsDropdown(taxonomySlug) {
        const $termSelect = $('#select-custom-term').empty();
        const taxObj = cptSchema.taxonomies ? cptSchema.taxonomies.find(t => t.slug === taxonomySlug) : null;

        if (taxObj && taxObj.terms && taxObj.terms.length > 0) {
            taxObj.terms.forEach(function(term) {
                $termSelect.append('<option value="' + escapeHtml(term.name) + '">' + escapeHtml(term.name) + '</option>');
            });
        }

        $termSelect.append('<option value="__new__">+ Enter new term / category name...</option>');

        if (!taxObj || !taxObj.terms || taxObj.terms.length === 0) {
            $('#input-custom-term').show();
        } else {
            $('#input-custom-term').hide();
        }
    }

    /**
     * Fetch Registered Fields & Schema for Selected Post Type
     */
    function fetchPostTypeSchema(postType, triggerAutoMatch) {
        $('#cpt-active-badge').text(postType);

        $.ajax({
            url: smartCptImporter.ajax_url,
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'smart_cpt_get_fields',
                nonce: smartCptImporter.nonce,
                post_type: postType
            },
            success: function(response) {
                if (response.success && response.data) {
                    cptSchema = response.data;

                    // Populate taxonomies in Step 1
                    populateCustomTaxonomiesDropdown();

                    // Enrich schema from CSV headers if any extra custom fields exist
                    enrichSchemaFromCsv();
                    updateAutoCategoryNotice();

                    renderTargetFieldsCanvas();
                    renderCategoryAccordion();
                    renderDraggableCsvColumns();

                    if (triggerAutoMatch && csvData.headers.length > 0) {
                        autoMatchFields();
                    }
                }
            }
        });
    }

    function detectCategoryColumn() {
        if (!csvData.headers || csvData.headers.length === 0) return '';

        // 1. Prefer registered taxonomies for this CPT
        if (cptSchema.taxonomies && cptSchema.taxonomies.length > 0) {
            for (let i = 0; i < cptSchema.taxonomies.length; i++) {
                if (csvData.headers.includes(cptSchema.taxonomies[i].slug)) {
                    return cptSchema.taxonomies[i].slug;
                }
            }
        }

        // 2. Fallback to generic taxonomy/category column names (excluding core post fields)
        for (let i = 0; i < csvData.headers.length; i++) {
            const raw = csvData.headers[i];
            const h = raw.toLowerCase().trim();
            if (CORE_FIELD_EXCLUSIONS.includes(h)) continue;
            if (h === 'category' || h === 'categories' || h === 'taxonomy' || h.includes('categor') || h.includes('taxonom')) {
                return raw;
            }
        }
        return '';
    }

    function updateAutoCategoryNotice() {
        const catCol = detectCategoryColumn();
        if (catCol && csvData.rowsSummary && csvData.rowsSummary.length > 0) {
            const sampleCat = csvData.rowsSummary[0].cols[catCol] || '';
            $('#auto-cat-text').html('Detected from CSV: Taxonomy column <strong>"' + escapeHtml(catCol) + '"</strong> found (Sample: <em>"' + escapeHtml(sampleCat) + '"</em>). Auto-categorization active.');
            if (!$('#toggle-custom-category').is(':checked')) {
                $('#auto-category-notice').stop(true, true).slideDown(200);
            }
        } else {
            $('#auto-category-notice').hide();
        }
    }

    /**
     * Check if CSV has columns not in schema and suggest adding them
     */
    function enrichSchemaFromCsv() {
        if (!csvData.headers || csvData.headers.length === 0) {
            return;
        }

        const knownSlugs = [];
        cptSchema.core.forEach(f => knownSlugs.push(f.slug));
        cptSchema.meta.forEach(f => knownSlugs.push(f.slug));
        cptSchema.repeaters.forEach(f => knownSlugs.push(f.slug));
        if (cptSchema.taxonomies) {
            cptSchema.taxonomies.forEach(t => knownSlugs.push(t.slug));
        }

        csvData.headers.forEach(function(col) {
            const cleanCol = col.trim();
            const lowerCol = cleanCol.toLowerCase();

            if (!knownSlugs.includes(cleanCol) && !CORE_FIELD_EXCLUSIONS.includes(lowerCol)) {
                if (csvData.previewRow && isJsonArray(csvData.previewRow[cleanCol])) {
                    cptSchema.repeaters.push({
                        slug: cleanCol,
                        label: formatLabel(cleanCol) + ' (Repeater)',
                        sub_fields: [
                            { slug: 'title', label: 'Title / Key' },
                            { slug: 'title_details', label: 'Title Details / Value' }
                        ]
                    });
                } else {
                    const isTax = (cptSchema.taxonomies && cptSchema.taxonomies.some(t => t.slug === cleanCol))
                        || lowerCol.includes('categor')
                        || lowerCol.includes('taxonom');
                    const isMedia = lowerCol.includes('image') || lowerCol.includes('photo') || lowerCol.includes('gallery') || lowerCol.includes('pdf');
                    cptSchema.meta.push({
                        slug: cleanCol,
                        label: formatLabel(cleanCol) + (isTax ? ' (Taxonomy)' : ''),
                        type: isTax ? 'taxonomy' : (isMedia ? 'media' : 'text')
                    });
                }
                knownSlugs.push(cleanCol);
            }
        });
    }

    function isJsonArray(str) {
        if (!str || typeof str !== 'string') return false;
        const trimmed = str.trim();
        return (trimmed.startsWith('[') && trimmed.endsWith(']'));
    }

    function formatLabel(str) {
        return str.replace(/[_-]/g, ' ').replace(/\b\w/g, l => l.toUpperCase());
    }

    /**
     * Render Target CPT Fields into Left Panel
     */
    function renderTargetFieldsCanvas() {
        const isOverrideActive = $('#toggle-custom-category').is(':checked');

        // 1. Render Core Fields
        const $coreContainer = $('#target-core-fields').empty();
        cptSchema.core.forEach(function(field) {
            $coreContainer.append(buildFieldSlotHtml(field, true));
        });

        // 2. Render JetEngine & Custom Meta Fields
        const $metaContainer = $('#target-meta-fields').empty();
        if (cptSchema.meta.length === 0) {
            $metaContainer.append('<div class="empty-meta-hint" style="color:#94a3b8; font-size:12px; font-style:italic;">No custom meta fields registered yet. Click "+ Add Slug" to add one.</div>');
        } else {
            cptSchema.meta.forEach(function(field) {
                // If override is active and this is a taxonomy field, hide it
                if (isOverrideActive && field.type === 'taxonomy') {
                    return;
                }
                $metaContainer.append(buildFieldSlotHtml(field, false));
            });
        }

        // 3. Render JetEngine Repeater Fields
        const $repContainer = $('#target-repeater-fields').empty();
        if (cptSchema.repeaters.length === 0) {
            $repContainer.append('<div class="empty-meta-hint" style="color:#94a3b8; font-size:12px; font-style:italic;">No repeater groups detected. Click "+ Add Repeater" or upload a CSV with repeater JSON.</div>');
        } else {
            cptSchema.repeaters.forEach(function(rep) {
                $repContainer.append(buildRepeaterBoxHtml(rep));
            });
        }

        bindDropSlotEvents();
    }

    /**
     * Build HTML for a single field slot
     */
    function buildFieldSlotHtml(field, isCore) {
        const mappedCol = fieldMapping[field.slug];
        let slotContent = '';

        if (mappedCol) {
            const previewVal = (csvData.previewRow && csvData.previewRow[mappedCol] !== undefined) ? csvData.previewRow[mappedCol] : '';
            slotContent = `
                <div class="mapped-col-badge">
                    <span class="dashicons dashicons-yes-alt" style="color:#059669; font-size:15px;"></span>
                    <span class="col-name">${escapeHtml(mappedCol)}</span>
                    <span class="preview-snippet" title="${escapeHtml(previewVal)}">(${escapeHtml(truncate(previewVal, 24))})</span>
                    <span class="btn-remove-mapping" data-target="${escapeHtml(field.slug)}" title="Remove mapping">&times;</span>
                </div>
            `;
        } else {
            slotContent = `
                <div class="empty-placeholder">
                    <span class="dashicons dashicons-move"></span>
                    <span>Drop CSV column here</span>
                </div>
            `;
        }

        return `
            <div class="field-slot-row" data-target="${escapeHtml(field.slug)}" data-type="${escapeHtml(field.type || 'text')}">
                <div class="field-meta">
                    <div class="field-title-wrap">
                        <span class="field-label">${escapeHtml(field.label)}</span>
                        ${field.required ? '<span class="field-req-tag">*</span>' : ''}
                    </div>
                    <code class="field-slug-badge">${escapeHtml(field.slug)}</code>
                    ${field.description ? `<span class="field-desc">${escapeHtml(field.description)}</span>` : ''}
                </div>
                <div class="drop-target-slot ${mappedCol ? 'has-mapping' : ''}" data-target="${escapeHtml(field.slug)}">
                    ${slotContent}
                </div>
            </div>
        `;
    }

    /**
     * Build HTML for a JetEngine Repeater Box
     */
    function buildRepeaterBoxHtml(rep) {
        const mappedCol = fieldMapping[rep.slug];
        let masterSlotContent = '';

        if (mappedCol) {
            const previewVal = (csvData.previewRow && csvData.previewRow[mappedCol] !== undefined) ? csvData.previewRow[mappedCol] : '';
            masterSlotContent = `
                <div class="mapped-col-badge">
                    <span class="dashicons dashicons-yes-alt" style="color:#059669; font-size:15px;"></span>
                    <span class="col-name">${escapeHtml(mappedCol)}</span>
                    <span class="preview-snippet" title="${escapeHtml(previewVal)}">(Repeater JSON)</span>
                    <span class="btn-remove-mapping" data-target="${escapeHtml(rep.slug)}" title="Remove mapping">&times;</span>
                </div>
            `;
        } else {
            masterSlotContent = `
                <div class="empty-placeholder">
                    <span class="dashicons dashicons-move"></span>
                    <span>Drop Repeater JSON column here (e.g. ${escapeHtml(rep.slug)})</span>
                </div>
            `;
        }

        let subFieldsHtml = '';
        if (rep.sub_fields && rep.sub_fields.length > 0) {
            rep.sub_fields.forEach(function(sub) {
                subFieldsHtml += `
                    <div class="subfield-row">
                        <span class="sub-label">↳ <code>${escapeHtml(sub.slug)}</code> (${escapeHtml(sub.label)}):</span>
                        <span class="sub-status" style="font-size:11px; color:#64748b;">Auto-extracted from Repeater JSON</span>
                    </div>
                `;
            });
        }

        return `
            <div class="repeater-card-box" data-target="${escapeHtml(rep.slug)}">
                <div class="repeater-header">
                    <div class="rep-title">
                        <span class="dashicons dashicons-grid-view"></span>
                        <span>${escapeHtml(rep.label)}</span>
                        <code class="field-slug-badge">${escapeHtml(rep.slug)}</code>
                    </div>
                </div>
                <div class="drop-target-slot master-repeater-slot" data-target="${escapeHtml(rep.slug)}">
                    ${masterSlotContent}
                </div>
                <div class="subfields-container">
                    ${subFieldsHtml}
                </div>
            </div>
        `;
    }

    /**
     * Render Draggable CSV Columns in Right Sticky Panel (Excluding post_type & ID)
     */
    function renderDraggableCsvColumns() {
        const $container = $('#csv-draggable-columns').empty();

        if (csvData.headers.length === 0) {
            $('#csv-cols-count').text(0);
            $container.append('<div class="csv-empty-prompt"><p>Upload a CSV file above to load columns.</p></div>');
            return;
        }

        // Hide administrative/system columns from draggable list
        const ignoredPills = ['post_type', 'id', 'id_number'];
        const displayHeaders = csvData.headers.filter(h => !ignoredPills.includes(h.toLowerCase().trim()));

        $('#csv-cols-count').text(displayHeaders.length);

        displayHeaders.forEach(function(col) {
            const isMapped = Object.values(fieldMapping).includes(col);
            const sampleVal = (csvData.previewRow && csvData.previewRow[col] !== undefined) ? String(csvData.previewRow[col]) : '';

            const $pill = $(`
                <div class="csv-col-pill ${isMapped ? 'is-mapped' : ''}" draggable="true" data-col="${escapeHtml(col)}">
                    <div class="pill-left">
                        <span class="dashicons dashicons-menu drag-handle"></span>
                        <div class="pill-info">
                            <span class="pill-name">${escapeHtml(col)}</span>
                            <span class="pill-val-preview" title="${escapeHtml(sampleVal)}">${escapeHtml(truncate(sampleVal, 22))}</span>
                        </div>
                    </div>
                    <div class="pill-status-dot" title="${isMapped ? 'Mapped' : 'Unmapped'}"></div>
                </div>
            `);

            // Drag Start
            $pill.on('dragstart', function(e) {
                $(this).addClass('is-dragging');
                e.originalEvent.dataTransfer.setData('text/plain', col);
            });

            // Drag End
            $pill.on('dragend', function() {
                $(this).removeClass('is-dragging');
            });

            // Click-to-map selector
            $pill.on('click', function() {
                $('.csv-col-pill').removeClass('active-pill');
                $(this).addClass('active-pill');
                activeSelectedPill = col;
                addLog('info', 'Selected column "' + col + '". Now click any target field on the left to map it.');
            });

            $container.append($pill);
        });
    }

    /**
     * Render CSV Category / Specialty Breakdown Accordion
     */
    function renderCategoryAccordion() {
        const $container = $('#category-accordion-list').empty();

        if (!csvData.rowsSummary || csvData.rowsSummary.length === 0) {
            $container.append('<div class="empty-meta-hint" style="color:#94a3b8; font-size:12px; font-style:italic;">Upload a CSV file to inspect detected categories and posts.</div>');
            $('#cat-summary-badge').text('0 Categories');
            return;
        }

        // If custom category override is active, show the override view
        if ($('#toggle-custom-category').is(':checked')) {
            updateCategoryAccordionForOverride();
            return;
        }

        // Detect taxonomy / category column in CSV
        const catCol = detectCategoryColumn() || csvData.headers[0] || 'category';

        // Group rows by category value
        const groups = {};
        csvData.rowsSummary.forEach(function(row) {
            const rawVal = (row.cols && row.cols[catCol]) ? row.cols[catCol].trim() : 'Uncategorized';
            // If comma-separated, split into individual categories or keep grouped
            const catVal = rawVal || 'Uncategorized';
            if (!groups[catVal]) {
                groups[catVal] = [];
            }
            groups[catVal].push(row);
        });

        const catNames = Object.keys(groups);
        $('#cat-summary-badge').text(catNames.length + ' Categories Found (' + catCol + ')');

        catNames.forEach(function(catName, catIndex) {
            const posts = groups[catName];
            let postsListHtml = '';

            posts.forEach(function(p) {
                postsListHtml += `
                    <div class="cat-post-item" title="${escapeHtml(p.title)}">
                        <span class="cat-post-index">#${p.index}</span>
                        <span class="cat-post-title">${escapeHtml(p.title)}</span>
                    </div>
                `;
            });

            // Open first category by default so user sees the doctors immediately
            const isOpenClass = (catIndex === 0) ? 'is-open' : '';

            const $item = $(`
                <div class="cat-accordion-item ${isOpenClass}" data-cat="${escapeHtml(catName)}">
                    <div class="cat-accordion-header">
                        <div class="cat-header-left">
                            <span class="dashicons dashicons-arrow-right-alt2 cat-chevron"></span>
                            <span class="cat-name-label">${escapeHtml(catName)}</span>
                        </div>
                        <span class="cat-count-pill">${posts.length} Posts</span>
                    </div>
                    <div class="cat-accordion-body">
                        <div class="cat-posts-grid">
                            ${postsListHtml}
                        </div>
                    </div>
                </div>
            `);

            // Accordion click toggle
            $item.find('.cat-accordion-header').on('click', function() {
                $item.toggleClass('is-open');
            });

            $container.append($item);
        });
    }

    /**
     * Update Category Accordion when Custom Category Override is Active
     */
    function updateCategoryAccordionForOverride() {
        const selectedTax = $('#select-custom-taxonomy option:selected').text();
        let selectedTerm = $('#select-custom-term').val();
        if (selectedTerm === '__new__' || !selectedTerm) {
            selectedTerm = $('#input-custom-term').val().trim() || 'Custom Category';
        }
        const total = csvData.totalRows || 0;

        const $container = $('#category-accordion-list').empty();
        $('#cat-summary-badge').text('Custom Override Active');

        $container.append(`
            <div class="cat-accordion-item is-open" style="border-color:#86efac; background:#f0fdf4;">
                <div class="cat-accordion-header" style="background:#dcfce7; cursor:default;">
                    <div class="cat-header-left">
                        <span class="dashicons dashicons-yes-alt" style="color:#059669;"></span>
                        <span class="cat-name-label" style="color:#166534;">All ${total} Posts Assigned to: "${escapeHtml(selectedTerm)}"</span>
                    </div>
                    <span class="cat-count-pill" style="background:#86efac; color:#065f46;">${total} Posts</span>
                </div>
                <div class="cat-accordion-body" style="background:#f0fdf4; display:block;">
                    <p style="margin:0; font-size:12px; color:#166534;">
                        Custom Category Override is active. Every post imported from this CSV will automatically be assigned to the category <strong>"${escapeHtml(selectedTerm)}"</strong> under taxonomy <strong>${escapeHtml(selectedTax)}</strong>. Individual category field mapping below is hidden.
                    </p>
                </div>
            </div>
        `);
    }

    /**
     * Bind Drop Events on Target Slots
     */
    function bindDropSlotEvents() {
        const $slots = $('.drop-target-slot');

        $slots.off('dragover dragleave drop click');

        $slots.on('dragover', function(e) {
            e.preventDefault();
            e.stopPropagation();
            $(this).addClass('drag-over');
        });

        $slots.on('dragleave', function(e) {
            e.preventDefault();
            e.stopPropagation();
            $(this).removeClass('drag-over');
        });

        $slots.on('drop', function(e) {
            e.preventDefault();
            e.stopPropagation();
            $(this).removeClass('drag-over');

            const colName = e.originalEvent.dataTransfer.getData('text/plain');
            const targetSlug = $(this).data('target');

            if (colName && targetSlug) {
                assignMapping(targetSlug, colName);
            }
        });

        // Click-to-map support
        $slots.on('click', function(e) {
            if ($(e.target).hasClass('btn-remove-mapping')) {
                return;
            }
            if (activeSelectedPill) {
                const targetSlug = $(this).data('target');
                assignMapping(targetSlug, activeSelectedPill);
                activeSelectedPill = null;
                $('.csv-col-pill').removeClass('active-pill');
            }
        });

        // Remove mapping button
        $('.btn-remove-mapping').off('click').on('click', function(e) {
            e.stopPropagation();
            const targetSlug = $(this).data('target');
            if (targetSlug && fieldMapping[targetSlug]) {
                delete fieldMapping[targetSlug];
                renderTargetFieldsCanvas();
                renderDraggableCsvColumns();
            }
        });
    }

    /**
     * Assign a CSV Column to a Target Slug
     */
    function assignMapping(targetSlug, colName) {
        fieldMapping[targetSlug] = colName;
        addLog('success', 'Mapped: ' + colName + ' ➔ ' + targetSlug);
        renderTargetFieldsCanvas();
        renderDraggableCsvColumns();
    }

    /**
     * Magic Auto-Match Fields (Matches CSV headers to Target Slugs)
     */
    function autoMatchFields() {
        if (!csvData.headers || csvData.headers.length === 0) {
            alert('Please upload a CSV file first.');
            return;
        }

        let matchCount = 0;

        // Collect all target slugs
        const allTargets = [];
        cptSchema.core.forEach(f => allTargets.push(f.slug));
        cptSchema.meta.forEach(f => allTargets.push(f.slug));
        cptSchema.repeaters.forEach(f => allTargets.push(f.slug));

        const isOverrideActive = $('#toggle-custom-category').is(':checked');

        allTargets.forEach(function(targetSlug) {
            // Don't auto-match taxonomy if override is active
            if (isOverrideActive) {
                const metaItem = cptSchema.meta.find(m => m.slug === targetSlug);
                if (metaItem && metaItem.type === 'taxonomy') return;
            }

            // Direct match
            if (csvData.headers.includes(targetSlug)) {
                fieldMapping[targetSlug] = targetSlug;
                matchCount++;
                return;
            }

            // Normalized match
            const normTarget = normalize(targetSlug);
            for (let i = 0; i < csvData.headers.length; i++) {
                const header = csvData.headers[i];
                if (normalize(header) === normTarget) {
                    fieldMapping[targetSlug] = header;
                    matchCount++;
                    return;
                }
            }
        });

        renderTargetFieldsCanvas();
        renderDraggableCsvColumns();
        addLog('success', '✨ Magic Auto-Match: ' + matchCount + ' fields automatically mapped!');
    }

    function normalize(str) {
        return str.toLowerCase().replace(/[\s_\-]/g, '');
    }

    /**
     * Action Buttons (Auto Match, Reset, Add Slug)
     */
    function initMappingButtons() {
        $('#btn-auto-match').on('click', function() {
            autoMatchFields();
        });

        $('#btn-reset-mapping').on('click', function() {
            if (confirm('Reset all field mappings?')) {
                fieldMapping = {};
                renderTargetFieldsCanvas();
                renderDraggableCsvColumns();
                addLog('info', 'Field mappings reset.');
            }
        });

        $('#btn-add-custom-slug').on('click', function() {
            const slug = prompt('Enter the meta field slug (e.g., document_pdf, event_date, custom_url):');
            if (slug) {
                const cleanSlug = slug.trim().toLowerCase().replace(/[^a-z0-9_\-]/g, '_');
                if (!cptSchema.meta.some(m => m.slug === cleanSlug)) {
                    cptSchema.meta.push({
                        slug: cleanSlug,
                        label: formatLabel(cleanSlug),
                        type: 'text'
                    });
                    renderTargetFieldsCanvas();
                    addLog('info', 'Added target slug "' + cleanSlug + '".');
                }
            }
        });

        $('#btn-add-repeater-slug').on('click', function() {
            const slug = prompt('Enter the JetEngine repeater slug (e.g., item_features, faq_list):');
            if (slug) {
                const cleanSlug = slug.trim().toLowerCase().replace(/[^a-z0-9_\-]/g, '_');
                if (!cptSchema.repeaters.some(r => r.slug === cleanSlug)) {
                    cptSchema.repeaters.push({
                        slug: cleanSlug,
                        label: formatLabel(cleanSlug) + ' (Repeater)',
                        sub_fields: [
                            { slug: 'title', label: 'Title / Key' },
                            { slug: 'title_details', label: 'Title Details / Value' }
                        ]
                    });
                    renderTargetFieldsCanvas();
                    addLog('info', 'Added repeater group "' + cleanSlug + '".');
                }
            }
        });
    }

    /**
     * Import Execution Controller
     */
    function initImportControls() {
        $('#btn-test-row').on('click', function() {
            if (!csvData.fileToken || csvData.totalRows === 0 || isRunning) {
                alert('Please upload a CSV file first.');
                return;
            }
            runTestFirstRow();
        });

        $('#btn-start-import').on('click', function() {
            if (!csvData.fileToken || csvData.totalRows === 0) {
                alert('Please upload a CSV file first.');
                return;
            }

            // Ensure post title is mapped or present
            if (!fieldMapping['post_title'] && !csvData.headers.includes('post_title') && !csvData.headers.includes('title')) {
                if (!confirm('Warning: "Post Title" is not mapped. Would you like to proceed anyway?')) {
                    return;
                }
            }

            startImport();
        });

        $('#btn-retry-failed').on('click', function() {
            if (!csvData.fileToken || failedRowIndices.length === 0 || isRunning) {
                return;
            }
            startRetryFailed();
        });

        $('#btn-stop-import').on('click', function() {
            if (confirm(smartCptImporter.strings.confirm_stop)) {
                stopImport();
            }
        });

        $('#btn-clear-log').on('click', function() {
            $('#log-console').empty();
            addLog('info', 'Console cleared.');
        });
    }

    function getGlobalTaxonomyPayload() {
        if (!$('#toggle-custom-category').is(':checked')) {
            return '';
        }
        const taxVal = $('#select-custom-taxonomy').val();
        let termVal = $('#select-custom-term').val();
        if (termVal === '__new__' || !termVal) {
            termVal = $('#input-custom-term').val().trim();
        }
        if (taxVal && termVal) {
            return JSON.stringify({ taxonomy: taxVal, term: termVal });
        }
        return '';
    }

    function runTestFirstRow() {
        isRunning = true;
        $('#btn-test-row').prop('disabled', true);
        $('#btn-start-import').prop('disabled', true);
        setStatusBadge('Testing Row #1...', 'running');
        addLog('info', 'Running 1st row dry-test import (temp CSV stays intact)...');

        $('html, body').animate({
            scrollTop: $('.progress-card').offset().top - 40
        }, 400);

        $.ajax({
            url: smartCptImporter.ajax_url,
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'smart_cpt_import_batch',
                nonce: smartCptImporter.nonce,
                file_token: csvData.fileToken,
                offset: 0,
                batch_size: 1,
                post_type: $('#target-post-type').val(),
                post_status: $('#target-post-status').val(),
                duplicate_mode: $('#duplicate-mode').val(),
                delimiter: csvData.delimiter,
                mapping: JSON.stringify(fieldMapping),
                repeater_mapping: JSON.stringify(repeaterMapping),
                global_taxonomy: getGlobalTaxonomyPayload()
            },
            success: function(response) {
                if (response.success && response.data && response.data.results && response.data.results.length > 0) {
                    const item = response.data.results[0];
                    setStatusBadge('Test Complete', 'completed');
                    addLog(item.status === 'error' ? 'error' : 'success', '[TEST ROW #1] ' + item.message);
                } else {
                    setStatusBadge('Test Failed', 'stopped');
                    addLog('error', '[TEST ROW #1] ' + (response.data && response.data.message ? response.data.message : 'Test failed.'));
                }
            },
            error: function(xhr, status, error) {
                setStatusBadge('Test Failed', 'stopped');
                addLog('error', '[TEST ROW #1] Network error: ' + error);
            },
            complete: function() {
                isRunning = false;
                $('#btn-test-row').prop('disabled', false);
                $('#btn-start-import').prop('disabled', false);
            }
        });
    }

    function startImport() {
        isRunning = true;
        isRetryingFailed = false;
        retryCount = 0;

        $('#btn-test-row').prop('disabled', true);
        $('#btn-retry-failed').hide();
        $('#btn-start-import').hide();
        $('#btn-stop-import').show();
        setStatusBadge('Importing...', 'running');
        addLog('info', smartCptImporter.strings.importing + ' (Starting from record ' + (currentOffset + 1) + ')');

        $('html, body').animate({
            scrollTop: $('.progress-card').offset().top - 40
        }, 400);

        processBatch();
    }

    function startRetryFailed() {
        isRunning = true;
        isRetryingFailed = true;
        retryCount = 0;
        retryQueue = failedRowIndices.slice();
        failedRowIndices = [];

        $('#btn-test-row').prop('disabled', true);
        $('#btn-retry-failed').hide();
        $('#btn-start-import').hide();
        $('#btn-stop-import').show();
        setStatusBadge('Retrying Failed...', 'running');
        addLog('info', 'Retrying ' + retryQueue.length + ' failed row(s)...');

        processRetryBatch();
    }

    function stopImport() {
        isRunning = false;
        if (isRetryingFailed) {
            if (retryQueue.length > 0) {
                failedRowIndices = Array.from(new Set(failedRowIndices.concat(retryQueue)));
                retryQueue = [];
            }
            isRetryingFailed = false;
            if (failedRowIndices.length > 0) {
                $('#btn-retry-failed')
                    .html('<span class="dashicons dashicons-update"></span> Retry Failed Rows (' + failedRowIndices.length + ')')
                    .show();
            }
        }
        $('#btn-test-row').prop('disabled', false);
        $('#btn-start-import').show().prop('disabled', currentOffset >= csvData.totalRows).html('<span class="dashicons dashicons-controls-play"></span> Resume Import');
        $('#btn-stop-import').hide();
        setStatusBadge('Paused', 'stopped');
        addLog('warning', smartCptImporter.strings.stopped);
    }

    function processRetryBatch() {
        if (!isRunning) return;
        if (retryQueue.length === 0) {
            finishImport();
            return;
        }

        const batchSize = parseInt($('#batch-size').val(), 10) || 3;
        const chunk = retryQueue.slice(0, batchSize);

        $.ajax({
            url: smartCptImporter.ajax_url,
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'smart_cpt_import_batch',
                nonce: smartCptImporter.nonce,
                file_token: csvData.fileToken,
                offset: 0,
                batch_size: chunk.length,
                row_indices: JSON.stringify(chunk),
                post_type: $('#target-post-type').val(),
                post_status: $('#target-post-status').val(),
                duplicate_mode: $('#duplicate-mode').val(),
                delimiter: csvData.delimiter,
                mapping: JSON.stringify(fieldMapping),
                repeater_mapping: JSON.stringify(repeaterMapping),
                global_taxonomy: getGlobalTaxonomyPayload()
            },
            success: function(response) {
                if (response.success && response.data) {
                    retryCount = 0;
                    retryQueue.splice(0, chunk.length);
                    if (response.data.results && response.data.results.length > 0) {
                        response.data.results.forEach(function(item) {
                            if (item.status === 'success') {
                                countSuccess++;
                                if (countError > 0) countError--;
                                addLog('success', '[RETRY] #' + item.row_index + ' ' + item.message);
                            } else if (item.status === 'skipped') {
                                countSkipped++;
                                if (countError > 0) countError--;
                                addLog('warning', '[RETRY] #' + item.row_index + ' ' + item.message);
                            } else {
                                failedRowIndices.push(item.row_index);
                                addLog('error', '[RETRY] #' + item.row_index + ' ' + item.message);
                            }
                        });
                        updateCountersUI();
                    }
                    setTimeout(processRetryBatch, 200);
                } else {
                    handleBatchFailure(response.data ? response.data.message : 'Server returned an error.');
                }
            },
            error: function(xhr, status, error) {
                handleBatchFailure('Network error: ' + error);
            }
        });
    }

    function processBatch() {
        if (!isRunning) return;

        const batchSize = parseInt($('#batch-size').val(), 10) || 3;

        $.ajax({
            url: smartCptImporter.ajax_url,
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'smart_cpt_import_batch',
                nonce: smartCptImporter.nonce,
                file_token: csvData.fileToken,
                offset: currentOffset,
                batch_size: batchSize,
                post_type: $('#target-post-type').val(),
                post_status: $('#target-post-status').val(),
                duplicate_mode: $('#duplicate-mode').val(),
                delimiter: csvData.delimiter,
                mapping: JSON.stringify(fieldMapping),
                repeater_mapping: JSON.stringify(repeaterMapping),
                global_taxonomy: getGlobalTaxonomyPayload()
            },
            success: function(response) {
                if (response.success && response.data) {
                    retryCount = 0;
                    const data = response.data;

                    if (data.results && data.results.length > 0) {
                        data.results.forEach(function(item) {
                            if (item.status === 'success') {
                                countSuccess++;
                                addLog('success', '#' + item.row_index + ' ' + item.message);
                            } else if (item.status === 'skipped') {
                                countSkipped++;
                                addLog('warning', '#' + item.row_index + ' ' + item.message);
                            } else {
                                countError++;
                                if (item.row_index) {
                                    failedRowIndices.push(item.row_index);
                                }
                                addLog('error', '#' + item.row_index + ' ' + item.message);
                            }
                        });
                        updateCountersUI();
                    }

                    currentOffset = data.next_offset;
                    const percent = Math.min(100, Math.round((currentOffset / csvData.totalRows) * 100));
                    updateProgressUI(percent, currentOffset, csvData.totalRows);

                    if (data.is_finished || currentOffset >= csvData.totalRows) {
                        finishImport();
                    } else {
                        setTimeout(processBatch, 200);
                    }
                } else {
                    handleBatchFailure(response.data ? response.data.message : 'Server returned an error.');
                }
            },
            error: function(xhr, status, error) {
                handleBatchFailure('Network error: ' + error);
            }
        });
    }

    function handleBatchFailure(errMsg) {
        retryCount++;
        addLog('error', 'Batch failed at record ' + (currentOffset + 1) + '. Retry ' + retryCount + '/' + MAX_RETRIES + '... (' + errMsg + ')');

        if (retryCount <= MAX_RETRIES) {
            setTimeout(isRetryingFailed ? processRetryBatch : processBatch, 2000);
        } else {
            addLog('error', 'Max retries reached. Stopping import.');
            stopImport();
            alert('Import halted due to repeated errors. You can click "Resume Import" to continue.');
        }
    }

    function finishImport() {
        isRunning = false;
        isRetryingFailed = false;
        setStatusBadge('Completed', 'completed');
        updateProgressUI(100, csvData.totalRows, csvData.totalRows);
        $('#btn-stop-import').hide();
        $('#btn-test-row').prop('disabled', false);
        $('#btn-start-import').show().text('Import Complete!').prop('disabled', true);

        addLog('success', '==================================================');
        addLog('success', smartCptImporter.strings.completed);
        addLog('info', 'Final Summary: ' + countSuccess + ' Created/Updated, ' + countSkipped + ' Skipped, ' + countError + ' Errors.');
        addLog('success', '==================================================');

        if (failedRowIndices.length > 0) {
            $('#btn-test-row').prop('disabled', false);
            $('#btn-retry-failed')
                .html('<span class="dashicons dashicons-update"></span> Retry Failed Rows (' + failedRowIndices.length + ')')
                .show();
            addLog('warning', failedRowIndices.length + ' failed row(s) can be retried using "Retry Failed Rows". Temporary CSV kept until resolved.');
        } else {
            $('#btn-retry-failed').hide();
            $('#btn-test-row').prop('disabled', true);
            const cleanupToken = csvData.fileToken;
            csvData.fileToken = '';
            if (cleanupToken) {
                $.post(smartCptImporter.ajax_url, {
                    action: 'smart_cpt_cleanup',
                    nonce: smartCptImporter.nonce,
                    file_token: cleanupToken
                });
            }
        }
    }

    function updateProgressUI(percent, current, total) {
        $('#progress-bar').css('width', percent + '%');
        $('#progress-percent').text(percent + '%');
        $('#progress-count').text(current + ' of ' + total + ' processed');
    }

    function resetCounters(total) {
        countSuccess = 0;
        countSkipped = 0;
        countError = 0;
        $('#stat-total').text(total);
        $('#stat-success').text('0');
        $('#stat-skipped').text('0');
        $('#stat-error').text('0');
        updateProgressUI(0, 0, total);
    }

    function updateCountersUI() {
        $('#stat-success').text(countSuccess);
        $('#stat-skipped').text(countSkipped);
        $('#stat-error').text(countError);
    }

    function setStatusBadge(text, className) {
        const $badge = $('#current-status-badge');
        $badge.text(text).removeClass('running completed stopped');
        if (className) {
            $badge.addClass(className);
        }
    }

    function addLog(type, message) {
        const safeType = ['info', 'success', 'warning', 'error'].includes(type) ? type : 'info';
        const time = new Date().toLocaleTimeString();
        const $entry = $('<div class="log-entry ' + safeType + '"><span class="log-time">[' + escapeHtml(time) + ']</span><span class="log-msg"></span></div>');
        $entry.find('.log-msg').text(message);

        const $console = $('#log-console');
        $console.append($entry);
        $console.scrollTop($console[0].scrollHeight);
    }

    function truncate(str, maxLen) {
        if (!str) return '';
        return str.length > maxLen ? str.substring(0, maxLen) + '...' : str;
    }

    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

})(jQuery);
