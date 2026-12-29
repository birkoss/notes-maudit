<?php

include(__DIR__ . "/../config.php");

require_once(__DIR__ . "/../includes/auth.php");
require_once(__DIR__ . "/../includes/year.php");
require_once(__DIR__ . "/../includes/group.php");
require_once(__DIR__ . "/../includes/term.php");
require_once(__DIR__ . "/../includes/competency.php");
require_once(__DIR__ . "/../includes/skill.php");

$user = Auth::requireUser();

$currentYear = Year::current();
$groups = $currentYear ? Group::all($user['id'], $currentYear['id']) : [];
$terms = $currentYear ? Term::allForYear($currentYear['id']) : [];
$competencies = Competency::all();
$skills = Skill::all($user['id']);

$skillsForJs = array_map(function ($skill) {
    $ids = [];
    if (!empty($skill['competency_ids'])) {
        $ids = array_map('intval', explode(',', $skill['competency_ids']));
    }
    return [
        'id' => (int) $skill['id'],
        'name' => $skill['name'],
        'competency_ids' => $ids,
    ];
}, $skills);

$pageTitle = 'Notes';
$currentNav = 'home';

include(__DIR__ . '/../includes/header.php');
?>
    <div class="dashboard-filters" id="dashboard-filters">
        <div class="app-field dashboard-filter-primary">
            <label for="filter-group">Groupe</label>
            <select id="filter-group">
                <option value="">Choisir un groupe</option>
                <?php foreach ($groups as $group): ?>
                    <option value="<?= (int) $group['id'] ?>"><?= htmlspecialchars($group['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="app-field">
            <label for="filter-term">Étape</label>
            <select id="filter-term" disabled>
                <option value="">Toutes les étapes</option>
                <?php foreach ($terms as $term): ?>
                    <option value="<?= (int) $term['id'] ?>">Étape <?= htmlspecialchars($term['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="app-field">
            <label for="filter-competency">Compétence</label>
            <select id="filter-competency" disabled>
                <option value="">Toutes les compétences</option>
                <?php foreach ($competencies as $competency): ?>
                    <option value="<?= (int) $competency['id'] ?>"><?= htmlspecialchars($competency['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="app-field">
            <label for="filter-skill">Habileté</label>
            <select id="filter-skill" disabled>
                <option value="">Toutes les habiletés</option>
                <?php foreach ($skills as $skill): ?>
                    <option value="<?= (int) $skill['id'] ?>"><?= htmlspecialchars($skill['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>

    <div id="dashboard-content" class="dashboard-content" aria-live="polite">
        <p class="app-page-lead">Choisissez un groupe pour afficher le tableau.</p>
    </div>

    <div class="modal fade" id="noteModal" tabindex="-1" aria-labelledby="noteModalTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content note-modal">
                <div class="modal-header">
                    <div>
                        <h2 class="modal-title fs-5" id="noteModalTitle">Notation</h2>
                        <p class="note-modal-meta mb-0" id="noteModalMeta"></p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body" id="noteModalBody">
                    <p class="app-page-lead mb-0">Chargement…</p>
                </div>
            </div>
        </div>
    </div>

    <script>
    (function () {
        const skillsData = <?= json_encode($skillsForJs, JSON_UNESCAPED_UNICODE) ?>;
        const groupSelect = document.getElementById('filter-group');
        const termSelect = document.getElementById('filter-term');
        const competencySelect = document.getElementById('filter-competency');
        const skillSelect = document.getElementById('filter-skill');
        const contentEl = document.getElementById('dashboard-content');
        const modalEl = document.getElementById('noteModal');
        const modalTitle = document.getElementById('noteModalTitle');
        const modalMeta = document.getElementById('noteModalMeta');
        const modalBody = document.getElementById('noteModalBody');
        let modal = null;
        let loadTimer = null;
        let writingSaveTimer = null;
        let activeCell = null;

        let selectedStudentId = null;

        function getModal() {
            if (!modal) {
                modal = new bootstrap.Modal(modalEl);
            }
            return modal;
        }

        function refreshSkillOptions() {
            const competencyId = parseInt(competencySelect.value || '0', 10);
            const currentSkill = skillSelect.value;
            skillSelect.innerHTML = '';

            const emptyOption = document.createElement('option');
            emptyOption.value = '';
            emptyOption.textContent = 'Toutes les habiletés';
            skillSelect.appendChild(emptyOption);

            let keepCurrent = false;
            skillsData.forEach(function (skill) {
                if (competencyId > 0 && skill.competency_ids.indexOf(competencyId) === -1) {
                    return;
                }
                const option = document.createElement('option');
                option.value = String(skill.id);
                option.textContent = skill.name;
                skillSelect.appendChild(option);
                if (String(skill.id) === currentSkill) {
                    keepCurrent = true;
                }
            });

            skillSelect.value = keepCurrent ? currentSkill : '';
        }

        function setSecondaryFiltersEnabled(enabled) {
            termSelect.disabled = !enabled;
            competencySelect.disabled = !enabled;
            skillSelect.disabled = !enabled;
            if (!enabled) {
                termSelect.value = '';
                competencySelect.value = '';
                skillSelect.value = '';
            }
        }

        function getFilterParams() {
            const params = new URLSearchParams();
            if (!groupSelect.value) {
                return params;
            }
            params.set('group_id', groupSelect.value);
            if (termSelect.value) params.set('term_id', termSelect.value);
            if (competencySelect.value) params.set('competency_id', competencySelect.value);
            if (skillSelect.value) params.set('skill_id', skillSelect.value);
            if (selectedStudentId) params.set('student_id', selectedStudentId);
            return params;
        }

        function syncUrl() {
            const params = getFilterParams();
            const query = params.toString();
            const nextUrl = query ? (window.location.pathname + '?' + query) : window.location.pathname;
            const current = window.location.pathname + window.location.search;
            if (nextUrl !== current) {
                history.replaceState(null, '', nextUrl);
            }
        }

        function applyFiltersFromUrl() {
            const params = new URLSearchParams(window.location.search);
            groupSelect.value = params.get('group_id') || '';

            if (!groupSelect.value) {
                setSecondaryFiltersEnabled(false);
                selectedStudentId = null;
                return false;
            }

            setSecondaryFiltersEnabled(true);
            selectedStudentId = params.get('student_id') || null;
            termSelect.value = params.get('term_id') || '';
            competencySelect.value = params.get('competency_id') || '';
            refreshSkillOptions();
            const skillId = params.get('skill_id') || '';
            if (skillId && [].some.call(skillSelect.options, function (opt) { return opt.value === skillId; })) {
                skillSelect.value = skillId;
            } else {
                skillSelect.value = '';
            }
            return true;
        }

        function showChooseGroupMessage() {
            contentEl.innerHTML = '<p class="app-page-lead">Choisissez un groupe pour afficher le tableau.</p>';
        }

        function hasSecondaryFilter() {
            return !!(termSelect.value || competencySelect.value || skillSelect.value);
        }

        function showChooseFilterMessage() {
            contentEl.innerHTML = '<p class="app-page-lead">Choisissez une étape, une compétence ou une habileté.</p>';
        }

        function loadContent() {
            const params = getFilterParams();
            syncUrl();

            if (!groupSelect.value) {
                setSecondaryFiltersEnabled(false);
                showChooseGroupMessage();
                return;
            }

            setSecondaryFiltersEnabled(true);
            if (!hasSecondaryFilter()) {
                showChooseFilterMessage();
                return;
            }

            contentEl.classList.add('is-loading');
            contentEl.innerHTML = '<p class="app-page-lead">Chargement…</p>';

            params.set('_', String(Date.now()));
            fetch('/dashboard-content.php?' + params.toString(), {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                cache: 'no-store',
            })
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error('Erreur réseau');
                    }
                    return response.text();
                })
                .then(function (html) {
                    contentEl.innerHTML = html;
                    applyStudentFilter();
                })
                .catch(function () {
                    contentEl.innerHTML = '<p class="app-page-lead">Impossible de charger le contenu.</p>';
                })
                .finally(function () {
                    contentEl.classList.remove('is-loading');
                });
        }

        function applyStudentFilter() {
            const rows = contentEl.querySelectorAll('.student-row');
            if (!selectedStudentId) {
                rows.forEach(function (row) {
                    row.hidden = false;
                });
                return;
            }

            let found = false;
            rows.forEach(function (row) {
                const keep = row.dataset.studentId === selectedStudentId;
                if (keep) {
                    found = true;
                }
                row.hidden = !keep;
            });

            if (rows.length > 0 && !found) {
                selectedStudentId = null;
                rows.forEach(function (row) {
                    row.hidden = false;
                });
                syncUrl();
            }
        }

        function scheduleLoad() {
            clearTimeout(loadTimer);
            loadTimer = setTimeout(loadContent, 100);
        }

        function selectedValue(task) {
            if (!task.has_note) {
                return '';
            }
            if (task.is_ne || task.note === null) {
                return 'ne';
            }
            return String(task.note);
        }

        function noteFromWritingRate(rate, thresholds) {
            const entries = Object.keys(thresholds)
                .map(function (key) {
                    return { note: parseInt(key, 10), upper: Number(thresholds[key]) };
                })
                .sort(function (a, b) {
                    return a.upper - b.upper;
                });
            for (let i = 0; i < entries.length; i++) {
                if (rate < entries[i].upper) {
                    return entries[i].note;
                }
            }
            return 1;
        }

        function parseWritingInputs(row) {
            const wordsInput = row.querySelector('.note-modal-words');
            const errorsInput = row.querySelector('.note-modal-errors');
            if (!wordsInput || !errorsInput) {
                return { ok: true, words: '', errors: '' };
            }
            const words = String(wordsInput.value || '').trim();
            const errors = String(errorsInput.value || '').trim();
            if (words === '' && errors === '') {
                return { ok: true, words: '', errors: '' };
            }
            if (words === '' || errors === '') {
                return { ok: false };
            }
            if (!/^\d+$/.test(words) || !/^\d+$/.test(errors)) {
                return { ok: false };
            }
            const wordCount = parseInt(words, 10);
            const errorCount = parseInt(errors, 10);
            if (wordCount < 1 || errorCount < 0) {
                return { ok: false };
            }
            return { ok: true, words: words, errors: errors, wordCount: wordCount, errorCount: errorCount };
        }

        function getWritingThresholds() {
            if (modalBody.dataset.isWriting !== '1') {
                return null;
            }
            try {
                return JSON.parse(modalBody.dataset.writingThresholds || 'null');
            } catch (e) {
                return null;
            }
        }

        function applyWritingNoteFromInputs(row, thresholds) {
            const parsed = parseWritingInputs(row);
            if (!parsed.ok || parsed.wordCount === undefined) {
                return false;
            }
            const rate = (parsed.errorCount / parsed.wordCount) * 100;
            const note = noteFromWritingRate(rate, thresholds);
            const selectEl = row.querySelector('.note-modal-select');
            if (!selectEl) {
                return false;
            }
            const nextValue = String(note);
            if (selectEl.value !== nextValue) {
                selectEl.value = nextValue;
            }
            return true;
        }

        function scheduleWritingSave(row) {
            if (writingSaveTimer) {
                clearTimeout(writingSaveTimer);
                writingSaveTimer = null;
            }
            const thresholds = getWritingThresholds();
            if (!thresholds || !applyWritingNoteFromInputs(row, thresholds)) {
                return;
            }
            const selectEl = row.querySelector('.note-modal-select');
            if (!selectEl || !selectEl.value) {
                return;
            }
            writingSaveTimer = setTimeout(function () {
                writingSaveTimer = null;
                saveNote(selectEl, { close: false });
            }, 500);
        }

        function displayRate(rate) {
            if (rate === null || rate === undefined) {
                return '—';
            }
            return String(rate) + ' %';
        }

        function displayErrorRateAverage(rate) {
            if (rate === null || rate === undefined) {
                return '—';
            }
            const value = Number(rate);
            if (Number.isNaN(value)) {
                return '—';
            }
            return value.toFixed(1) + ' %';
        }

        function displayAverage(average) {
            if (average === null || average === undefined) {
                return '—';
            }
            if (average === 'N/E') {
                return 'N/E';
            }
            return String(average);
        }

        function displayNote(note, cleared) {
            if (cleared) {
                return '—';
            }
            if (note === null) {
                return 'N/E';
            }
            if (note === undefined) {
                return '—';
            }
            return String(note);
        }

        function numericNoteFromCell(text) {
            const value = String(text || '').trim();
            if (value === '' || value === '—' || value === 'N/E') {
                return null;
            }
            const note = parseInt(value, 10);
            if (note < 1 || note > 5) {
                return null;
            }
            return note;
        }

        function modeFromNotes(values) {
            const counts = {};
            values.forEach(function (value) {
                if (value === null) {
                    return;
                }
                counts[value] = (counts[value] || 0) + 1;
            });
            let bestValue = null;
            let bestCount = 0;
            let tied = false;
            Object.keys(counts).forEach(function (key) {
                const value = parseInt(key, 10);
                const count = counts[key];
                if (count > bestCount) {
                    bestCount = count;
                    bestValue = value;
                    tied = false;
                } else if (count === bestCount) {
                    tied = true;
                }
            });
            return (tied || bestCount < 2) ? null : bestValue;
        }

        function updateStudentMode(studentId) {
            const row = contentEl.querySelector('.student-row[data-student-id="' + studentId + '"]');
            if (!row) {
                return;
            }
            const values = [];
            row.querySelectorAll('.note-cell[data-mode="task"]').forEach(function (cell) {
                values.push(numericNoteFromCell(cell.textContent));
            });
            const modeCell = row.querySelector('[data-student-mode]');
            if (!modeCell) {
                return;
            }
            const mode = modeFromNotes(values);
            modeCell.textContent = mode === null ? '—' : String(mode);
        }

        function openNoteModal(cell) {
            activeCell = cell;
            const studentId = cell.dataset.studentId;
            const skillId = cell.dataset.skillId;
            const termId = cell.dataset.termId;
            const focusTaskId = cell.dataset.taskId || '';

            if (writingSaveTimer) {
                clearTimeout(writingSaveTimer);
                writingSaveTimer = null;
            }

            modalTitle.textContent = 'Notation';
            modalMeta.textContent = '';
            modalBody.innerHTML = '<p class="app-page-lead mb-0">Chargement…</p>';
            getModal().show();

            const params = new URLSearchParams({
                student_id: studentId,
                skill_id: skillId,
                term_id: termId,
            });

            params.set('_', String(Date.now()));
            fetch('/note-modal.php?' + params.toString(), {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                cache: 'no-store',
            })
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error('Erreur');
                    }
                    return response.json();
                })
                .then(function (data) {
                    const competencies = (data.skill.competencies || []).join(', ');
                    modalTitle.textContent = data.student.name + ' — ' + data.skill.name;
                    modalMeta.textContent = competencies
                        ? 'Compétences : ' + competencies
                        : 'Aucune compétence associée';

                    if (!data.tasks.length) {
                        modalBody.innerHTML = '<p class="app-page-lead mb-0">Aucune tâche pour cette habileté.</p>';
                        return;
                    }

                    const isWriting = !!data.is_writing;
                    const writingThresholds = data.writing_thresholds || null;
                    modalBody.dataset.isWriting = isWriting ? '1' : '0';
                    if (writingThresholds) {
                        modalBody.dataset.writingThresholds = JSON.stringify(writingThresholds);
                    } else {
                        delete modalBody.dataset.writingThresholds;
                    }

                    let html = '<div class="note-modal-list' + (isWriting ? ' is-writing' : '') + '">';
                    data.tasks.forEach(function (task) {
                        html += '<div class="note-modal-row' + (focusTaskId && String(task.task_id) === focusTaskId ? ' is-focused' : '') + '">';
                        html += '<div class="note-modal-task">';
                        html += '<div class="note-modal-task-name">' + escapeHtml(task.task_name) + '</div>';
                        html += '<div class="note-modal-task-skill">' + escapeHtml(data.skill.name);
                        if (competencies) {
                            html += ' <span class="note-modal-competencies">(' + escapeHtml(competencies) + ')</span>';
                        }
                        html += '</div></div>';
                        html += '<div class="note-modal-controls">';
                        if (isWriting) {
                            html += '<div class="note-modal-writing">';
                            html += '<label class="note-modal-writing-field">Mots';
                            html += '<input type="number" class="note-modal-words" min="1" step="1" inputmode="numeric" value="">';
                            html += '</label>';
                            html += '<label class="note-modal-writing-field">Fautes';
                            html += '<input type="number" class="note-modal-errors" min="0" step="1" inputmode="numeric" value="">';
                            html += '</label>';
                            html += '</div>';
                        }
                        html += '<select class="note-modal-select" data-task-id="' + task.task_id + '" data-student-id="' + data.student.id + '" data-skill-id="' + data.skill.id + '" data-term-id="' + data.term_id + '">';
                        html += '<option value="">Choisir…</option>';
                        Object.keys(data.scale).forEach(function (key) {
                            const selected = selectedValue(task) === key ? ' selected' : '';
                            html += '<option value="' + key + '"' + selected + '>' + escapeHtml(data.scale[key]) + '</option>';
                        });
                        html += '</select></div></div>';
                    });
                    html += '</div>';
                    modalBody.innerHTML = html;

                    if (isWriting) {
                        data.tasks.forEach(function (task) {
                            const selectEl = modalBody.querySelector(
                                '.note-modal-select[data-task-id="' + task.task_id + '"]'
                            );
                            if (!selectEl) {
                                return;
                            }
                            const row = selectEl.closest('.note-modal-row');
                            const wordsInput = row.querySelector('.note-modal-words');
                            const errorsInput = row.querySelector('.note-modal-errors');
                            if (wordsInput) {
                                wordsInput.value = task.word_count === null || task.word_count === undefined
                                    ? ''
                                    : String(task.word_count);
                            }
                            if (errorsInput) {
                                errorsInput.value = task.error_count === null || task.error_count === undefined
                                    ? ''
                                    : String(task.error_count);
                            }
                        });
                    }
                })
                .catch(function () {
                    modalBody.innerHTML = '<p class="app-page-lead mb-0">Impossible de charger la notation.</p>';
                });
        }

        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }

        function saveNote(selectEl, options) {
            const opts = options || {};
            const closeModal = opts.close !== false;
            const row = selectEl.closest('.note-modal-row');
            const parsed = row ? parseWritingInputs(row) : { ok: true, words: '', errors: '' };
            if (!parsed.ok) {
                alert('Indiquez un nombre de mots (≥ 1) et de fautes (≥ 0), ou laissez les deux vides.');
                return;
            }

            const body = new URLSearchParams({
                student_id: selectEl.dataset.studentId,
                task_id: selectEl.dataset.taskId,
                skill_id: selectEl.dataset.skillId,
                term_id: selectEl.dataset.termId,
                note: selectEl.value,
                word_count: parsed.words,
                error_count: parsed.errors,
            });

            if (closeModal) {
                selectEl.disabled = true;
                if (row) {
                    row.querySelectorAll('.note-modal-words, .note-modal-errors').forEach(function (input) {
                        input.disabled = true;
                    });
                }
            }

            fetch('/note-save.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: body.toString(),
            })
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error('Erreur');
                    }
                    return response.json();
                })
                .then(function (data) {
                    // Update skill average cell
                    const skillCell = contentEl.querySelector(
                        '.note-cell[data-mode="skill"][data-student-id="' + data.student_id + '"][data-skill-id="' + data.skill_id + '"]'
                    );
                    if (skillCell) {
                        skillCell.textContent = displayAverage(data.average);
                    }

                    contentEl.querySelectorAll('[data-task-rate="' + data.task_id + '"]').forEach(function (rateCell) {
                        rateCell.textContent = displayRate(data.rate);
                    });

                    // Update task cell if present
                    const taskCell = contentEl.querySelector(
                        '.note-cell[data-mode="task"][data-student-id="' + data.student_id + '"][data-skill-id="' + data.skill_id + '"][data-task-id="' + data.task_id + '"]'
                    );
                    if (taskCell) {
                        taskCell.textContent = displayNote(data.note, data.cleared);
                    }

                    if (activeCell && activeCell.dataset.mode === 'skill') {
                        activeCell.textContent = displayAverage(data.average);
                    }
                    if (activeCell && activeCell.dataset.mode === 'task' && activeCell.dataset.taskId === String(data.task_id)) {
                        activeCell.textContent = displayNote(data.note, data.cleared);
                    }

                    updateStudentMode(data.student_id);

                    if (Object.prototype.hasOwnProperty.call(data, 'error_rate_average')) {
                        const errorRateEl = contentEl.querySelector(
                            '[data-student-error-rate="' + data.student_id + '"][data-skill-id="' + data.skill_id + '"]'
                        );
                        if (errorRateEl) {
                            errorRateEl.textContent = displayErrorRateAverage(data.error_rate_average);
                        }
                    }

                    if (closeModal) {
                        getModal().hide();
                    }
                })
                .catch(function () {
                    alert('Impossible d’enregistrer la note.');
                })
                .finally(function () {
                    if (closeModal) {
                        selectEl.disabled = false;
                        if (row) {
                            row.querySelectorAll('.note-modal-words, .note-modal-errors').forEach(function (input) {
                                input.disabled = false;
                            });
                        }
                    }
                });
        }

        groupSelect.addEventListener('change', function () {
            selectedStudentId = null;
            if (!groupSelect.value) {
                setSecondaryFiltersEnabled(false);
                syncUrl();
                showChooseGroupMessage();
                return;
            }
            setSecondaryFiltersEnabled(true);
            refreshSkillOptions();
            scheduleLoad();
        });
        termSelect.addEventListener('change', scheduleLoad);
        competencySelect.addEventListener('change', function () {
            refreshSkillOptions();
            scheduleLoad();
        });
        skillSelect.addEventListener('change', scheduleLoad);

        contentEl.addEventListener('click', function (event) {
            const studentLink = event.target.closest('.filter-student');
            if (studentLink) {
                event.preventDefault();
                if (selectedStudentId === studentLink.dataset.studentId) {
                    selectedStudentId = null;
                } else {
                    selectedStudentId = studentLink.dataset.studentId;
                }
                applyStudentFilter();
                syncUrl();
                return;
            }

            const cell = event.target.closest('.note-cell');
            if (!cell) {
                return;
            }
            openNoteModal(cell);
        });

        modalBody.addEventListener('change', function (event) {
            const selectEl = event.target.closest('.note-modal-select');
            if (!selectEl) {
                return;
            }
            if (writingSaveTimer) {
                clearTimeout(writingSaveTimer);
                writingSaveTimer = null;
            }
            saveNote(selectEl, { close: true });
        });

        modalBody.addEventListener('input', function (event) {
            const writingInput = event.target.closest('.note-modal-words, .note-modal-errors');
            if (!writingInput) {
                return;
            }
            scheduleWritingSave(writingInput.closest('.note-modal-row'));
        });

        if (applyFiltersFromUrl()) {
            loadContent();
        } else {
            showChooseGroupMessage();
        }

        window.addEventListener('popstate', function () {
            if (applyFiltersFromUrl()) {
                loadContent();
            } else {
                showChooseGroupMessage();
            }
        });
    })();
    </script>
<?php

include(__DIR__ . '/../includes/footer.php');
