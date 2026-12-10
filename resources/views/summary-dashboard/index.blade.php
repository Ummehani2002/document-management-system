@extends('layouts.app')

@section('content')
    @php
        $activeTab = in_array($activeTab ?? 'entity', ['entity', 'project', 'category'], true) ? $activeTab : 'entity';
        $entityRows = $byEntity->map(fn ($row) => ['label' => $row->label, 'total' => $row->total]);
        $pdfEntityLabel = (int) $selectedEntityId > 0
            ? ($entities->firstWhere('id', $selectedEntityId)?->name ?? ('Entity #'.$selectedEntityId))
            : 'All entities';
        $selectedProjectRow = (int) $selectedProjectId > 0
            ? $filterProjects->firstWhere('id', $selectedProjectId)
            : null;
        $pdfProjectLabel = $selectedProjectRow
            ? trim($selectedProjectRow->project_number.' — '.$selectedProjectRow->project_name)
            : ((int) $selectedProjectId > 0 ? 'Project #'.$selectedProjectId : 'All projects');
    @endphp

    <h2>Dashboard</h2>
    <p style="color:#64748b; margin-top:-6px; margin-bottom:18px;">
        Summary reports — entity, project, and category wise document counts.
    </p>

    <div class="card" style="padding: 18px 20px; margin-bottom: 18px;">
        <form id="dash-filter-form" method="GET" action="{{ route('summary-dashboard') }}" style="display:flex; flex-wrap:wrap; gap:12px; align-items:flex-end;">
            <input type="hidden" name="tab" id="filter_tab" value="{{ $activeTab }}">
            <input type="hidden" name="entity_id" id="entity_id" value="{{ (int) $selectedEntityId > 0 ? (int) $selectedEntityId : '' }}">
            <input type="hidden" name="project_id" id="project_id" value="{{ (int) $selectedProjectId > 0 ? (int) $selectedProjectId : '' }}">
            <input type="hidden" name="main_folder" id="main_folder" value="{{ $selectedMainFolder }}">
            <input type="hidden" name="document_type" id="document_type" value="{{ $selectedDocumentType }}">
            <div>
                <label for="date_from" style="margin-bottom:6px;">From date</label>
                <input type="date" id="date_from" name="date_from" value="{{ $dateFrom }}">
            </div>
            <div>
                <label for="date_to" style="margin-bottom:6px;">To date</label>
                <input type="date" id="date_to" name="date_to" value="{{ $dateTo }}">
            </div>
            <button type="submit">Apply dates</button>
            <a href="{{ route('summary-dashboard', ['tab' => $activeTab]) }}" style="padding:10px 14px; color:#475569; text-decoration:none;">Reset</a>
        </form>
    </div>

    <div class="card" style="padding:0; overflow:hidden; margin-bottom:18px;">
        <div class="dash-tabs" role="tablist" aria-label="Dashboard reports">
            <button type="button" class="dash-tab {{ $activeTab === 'entity' ? 'is-active' : '' }}" data-tab="entity" role="tab" aria-selected="{{ $activeTab === 'entity' ? 'true' : 'false' }}">
                Entity-wise
            </button>
            <button type="button" class="dash-tab {{ $activeTab === 'project' ? 'is-active' : '' }}" data-tab="project" role="tab" aria-selected="{{ $activeTab === 'project' ? 'true' : 'false' }}">
                Project-wise
            </button>
            <button type="button" class="dash-tab {{ $activeTab === 'category' ? 'is-active' : '' }}" data-tab="category" role="tab" aria-selected="{{ $activeTab === 'category' ? 'true' : 'false' }}">
                Category-wise
            </button>
        </div>

        <div class="dash-tab-panel {{ $activeTab === 'entity' ? 'is-active' : '' }}" data-panel="entity" role="tabpanel">
            <div class="dash-panel-head">
                <div>
                    <h3 style="margin:0;">Entity-wise report</h3>
                    <p style="margin:6px 0 0; color:#64748b; font-size:0.92rem;">
                        {{ number_format($entityTabTotal) }} document(s) across {{ number_format($byEntity->count()) }} entit{{ $byEntity->count() === 1 ? 'y' : 'ies' }}.
                    </p>
                </div>
            </div>
            <section class="dash-section">
                @include('summary-dashboard._breakdown-table', [
                    'title' => 'Entity breakdown',
                    'rows' => $entityRows,
                    'total' => $entityTabTotal,
                    'totalLabel' => 'Total documents',
                    'downloadTab' => 'entity',
                ])
            </section>
        </div>

        <div class="dash-tab-panel {{ $activeTab === 'project' ? 'is-active' : '' }}" data-panel="project" role="tabpanel">
            <div class="dash-panel-filters">
                <div style="min-width: 220px;">
                    <label for="project_entity_select" style="margin-bottom:6px;">Entity</label>
                    <select id="project_entity_select" style="margin:0; min-width:220px;">
                        <option value="">All entities</option>
                        @foreach($entities as $entity)
                            <option value="{{ $entity->id }}" {{ (int) $selectedEntityId === (int) $entity->id ? 'selected' : '' }}>
                                {{ $entity->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <p style="margin:0; color:#64748b; font-size:0.88rem;">Choose an entity to narrow this report, or leave as all entities.</p>
            </div>
            <div class="dash-panel-head">
                <div>
                    <h3 style="margin:0;">Project-wise report</h3>
                    <p style="margin:6px 0 0; color:#64748b; font-size:0.92rem;">
                        {{ number_format($projectTabTotal) }} document(s) across {{ number_format($byProject->count()) }} project(s).
                        @if((int) $selectedEntityId > 0)
                            <span>Filtered by {{ $entities->firstWhere('id', $selectedEntityId)?->name }}.</span>
                        @endif
                    </p>
                </div>
            </div>
            <section class="dash-section">
                @include('summary-dashboard._breakdown-table', [
                    'title' => 'Project breakdown',
                    'rows' => $byProject,
                    'total' => $projectTabTotal,
                    'totalLabel' => 'Total documents (project count)',
                    'downloadTab' => 'project',
                ])
            </section>
        </div>

        <div class="dash-tab-panel {{ $activeTab === 'category' ? 'is-active' : '' }}" data-panel="category" role="tabpanel">
            <div class="dash-panel-filters">
                <div style="min-width: 220px;">
                    <label for="category_entity_select" style="margin-bottom:6px;">Entity</label>
                    <select id="category_entity_select" style="margin:0; min-width:220px;">
                        <option value="">All entities</option>
                        @foreach($entities as $entity)
                            <option value="{{ $entity->id }}" {{ (int) $selectedEntityId === (int) $entity->id ? 'selected' : '' }}>
                                {{ $entity->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div style="min-width: 280px;">
                    <label for="category_project_select" style="margin-bottom:6px;">Project</label>
                    <select id="category_project_select" style="margin:0; min-width:280px;" {{ (int) $selectedEntityId <= 0 ? 'disabled' : '' }}>
                        <option value="">All projects</option>
                        @foreach($filterProjects as $project)
                            <option value="{{ $project->id }}" {{ (int) $selectedProjectId === (int) $project->id ? 'selected' : '' }}>
                                {{ trim($project->project_number.' — '.$project->project_name) }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div id="category-project-contacts" style="display:{{ (int) $selectedProjectId > 0 ? 'flex' : 'none' }}; flex-wrap:wrap; gap:12px; align-items:flex-end;">
                    <div style="min-width: 220px;">
                        <label for="category_project_manager" style="margin-bottom:6px;">Project Manager</label>
                        <input
                            type="text"
                            id="category_project_manager"
                            value="{{ $selectedProjectManager !== '' ? $selectedProjectManager : '—' }}"
                            readonly
                            tabindex="-1"
                            style="margin:0; min-width:220px; background:#f8fafc; color:#475569; cursor:default;"
                        >
                    </div>
                    <div style="min-width: 220px;">
                        <label for="category_document_controller" style="margin-bottom:6px;">DC</label>
                        <input
                            type="text"
                            id="category_document_controller"
                            value="{{ $selectedDocumentController !== '' ? $selectedDocumentController : '—' }}"
                            readonly
                            tabindex="-1"
                            style="margin:0; min-width:220px; background:#f8fafc; color:#475569; cursor:default;"
                        >
                    </div>
                </div>
                <div style="min-width: 240px;">
                    <label for="category_main_folder_select" style="margin-bottom:6px;">Category</label>
                    <select id="category_main_folder_select" style="margin:0; min-width:240px;">
                        <option value="">All categories</option>
                        @foreach(array_keys($folderTree) as $mainFolderName)
                            <option value="{{ $mainFolderName }}" {{ $selectedMainFolder === $mainFolderName ? 'selected' : '' }}>
                                {{ $mainFolderName }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div style="min-width: 240px;">
                    <label for="category_document_type_select" style="margin-bottom:6px;">Folder</label>
                    <select id="category_document_type_select" style="margin:0; min-width:240px;" {{ $selectedMainFolder === '' ? 'disabled' : '' }}>
                        <option value="">All folders</option>
                        @if($selectedMainFolder !== '')
                            @foreach($folderTree[$selectedMainFolder] ?? [] as $subfolder)
                                <option value="{{ $subfolder }}" {{ $selectedDocumentType === $subfolder ? 'selected' : '' }}>
                                    {{ $subfolder }}
                                </option>
                            @endforeach
                        @endif
                    </select>
                </div>
            </div>
            <div class="dash-panel-head">
                <div>
                    <h3 style="margin:0;">Category-wise report</h3>
                    <p style="margin:6px 0 0; color:#64748b; font-size:0.92rem;">
                        {{ number_format($categoryTabTotal) }} document(s) in {{ number_format($folderHierarchy->count()) }} main folder{{ $folderHierarchy->count() === 1 ? '' : 's' }}.
                        Click a main folder to see its document types.
                    </p>
                    @if((int) $selectedProjectId > 0)
                        <p style="margin:8px 0 0; color:#0b1f3a; font-size:1rem; font-weight:600;">
                            Project document count: {{ number_format($categoryTabTotal) }}
                        </p>
                    @endif
                </div>
            </div>
            <section class="dash-section">
                @include('summary-dashboard._folder-hierarchy-table', [
                    'title' => 'Folder breakdown',
                    'rows' => $folderHierarchy,
                    'total' => $categoryTabTotal,
                    'totalLabel' => (int) $selectedProjectId > 0 ? 'Total documents (project count)' : 'Total documents',
                    'downloadTab' => 'category',
                ])
            </section>
        </div>
    </div>

    <style>
        .dash-tabs {
            display: flex;
            gap: 0;
            border-bottom: 1px solid #e2e8f0;
            background: #f8fafc;
            padding: 0 12px;
        }

        .dash-tab,
        .main-content button.dash-tab {
            appearance: none;
            border: none !important;
            background: #0b1f3a !important;
            color: #fff !important;
            font: inherit;
            font-size: 0.95rem;
            font-weight: 600 !important;
            padding: 12px 18px !important;
            cursor: pointer;
            border-bottom: 3px solid transparent !important;
            margin: 6px 4px !important;
            border-radius: 8px !important;
            box-shadow: none !important;
        }

        .dash-tab:hover,
        .main-content button.dash-tab:hover {
            color: #fff !important;
            background: #163a66 !important;
            box-shadow: none !important;
        }

        .dash-tab.is-active,
        .main-content button.dash-tab.is-active {
            color: #fff !important;
            border-bottom-color: transparent !important;
            background: #1d4ed8 !important;
        }

        .dash-tab-panel {
            display: none;
            padding: 20px;
        }

        .dash-tab-panel.is-active {
            display: block;
        }

        .dash-panel-head {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 12px;
            margin-bottom: 16px;
        }

        .dash-panel-filters {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            align-items: flex-end;
            margin-bottom: 16px;
            padding-bottom: 16px;
            border-bottom: 1px solid #e2e8f0;
        }

        .dash-download-btn {
            display: inline-flex;
            align-items: center;
            padding: 10px 14px;
            border-radius: 8px;
            background: #0b1f3a;
            color: #fff;
            text-decoration: none;
            font-size: 0.9rem;
            white-space: nowrap;
            border: none;
            cursor: pointer;
            font: inherit;
        }

        .dash-download-btn:hover {
            background: #2d3a52;
            color: #fff;
        }

        .dash-download-btn-light {
            background: #fff;
            color: #1e293b;
            border: 1px solid #e2e8f0;
        }

        .dash-download-btn-light:hover {
            background: #f1f5f9;
            color: #1e293b;
        }

        .dash-section {
            margin-top: 18px;
        }
    </style>

    <script src="https://cdn.jsdelivr.net/npm/jspdf@2.5.2/dist/jspdf.umd.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/jspdf-autotable@3.8.4/dist/jspdf.plugin.autotable.min.js"></script>
    <script>
        (function () {
            let activeTab = @json($activeTab);

            const entityData = @json($entityRows->values());
            const projectData = @json($byProject->values());
            const folderHierarchyData = @json($folderHierarchy->values());

            const reportMeta = {
                entityLabel: @json($pdfEntityLabel),
                projectLabel: @json($pdfProjectLabel),
                projectManager: @json($selectedProjectManager ?? ''),
                documentController: @json($selectedDocumentController ?? ''),
                mainFolder: @json($selectedMainFolder !== '' ? $selectedMainFolder : 'All categories'),
                documentType: @json($selectedDocumentType !== '' ? $selectedDocumentType : 'All folders'),
                dateFrom: @json($dateFrom ?: 'All dates'),
                dateTo: @json($dateTo ?: 'All dates'),
                selectedProjectId: @json((int) $selectedProjectId),
                entityTabTotal: @json((int) $entityTabTotal),
                projectTabTotal: @json((int) $projectTabTotal),
                categoryTabTotal: @json((int) $categoryTabTotal),
            };

            function switchTab(tab) {
                activeTab = tab;
                document.getElementById('filter_tab').value = tab;
                document.querySelectorAll('.dash-tab').forEach((button) => {
                    const isActive = button.dataset.tab === tab;
                    button.classList.toggle('is-active', isActive);
                    button.setAttribute('aria-selected', isActive ? 'true' : 'false');
                });
                document.querySelectorAll('.dash-tab-panel').forEach((panel) => {
                    panel.classList.toggle('is-active', panel.dataset.panel === tab);
                });
            }

            function tabTitle(tab) {
                if (tab === 'project') return 'Project-wise';
                if (tab === 'category') return 'Category-wise';
                return 'Entity-wise';
            }

            function tableRowsForTab(tab) {
                if (tab === 'project') return projectData;
                if (tab === 'category') {
                    const rows = [];
                    folderHierarchyData.forEach(function (group) {
                        rows.push({ label: group.label, total: group.total, isParent: true });
                        (group.children || []).forEach(function (child) {
                            rows.push({ label: '    ' + child.label, total: child.total, isParent: false });
                        });
                    });
                    return rows;
                }
                return entityData;
            }

            function totalForTab(tab) {
                if (tab === 'project') return reportMeta.projectTabTotal;
                if (tab === 'category') return reportMeta.categoryTabTotal;
                return reportMeta.entityTabTotal;
            }

            function totalLabelForTab(tab) {
                if (tab === 'category' && reportMeta.selectedProjectId > 0) {
                    return 'Total documents (project count)';
                }
                if (tab === 'project') {
                    return 'Total documents (project count)';
                }
                return 'Total documents';
            }

            function addBreakdownTable(doc, title, rows, total, totalLabel, startY) {
                const margin = 14;
                let y = startY;

                if (y > doc.internal.pageSize.getHeight() - 40) {
                    doc.addPage();
                    y = 16;
                }

                doc.setFont('helvetica', 'bold');
                doc.setFontSize(11);
                doc.setTextColor(33, 45, 62);
                doc.text(title, margin, y);
                y += 3;

                doc.autoTable({
                    startY: y,
                    head: [[
                        { content: 'Name', styles: { halign: 'left' } },
                        { content: 'Documents', styles: { halign: 'right' } },
                    ]],
                    body: rows.map(function (row) {
                        return [
                            { content: String(row.label), styles: { halign: 'left' } },
                            { content: Number(row.total).toLocaleString(), styles: { halign: 'right' } },
                        ];
                    }),
                    foot: [[
                        { content: totalLabel, styles: { halign: 'left', fontStyle: 'bold' } },
                        { content: Number(total).toLocaleString(), styles: { halign: 'right', fontStyle: 'bold' } },
                    ]],
                    theme: 'striped',
                    styles: { fontSize: 9, cellPadding: 2 },
                    headStyles: { fillColor: [33, 45, 62], textColor: 255 },
                    footStyles: { fillColor: [248, 250, 252], textColor: [33, 45, 62], fontStyle: 'bold' },
                    columnStyles: {
                        0: { halign: 'left' },
                        1: { halign: 'right', cellWidth: 32 },
                    },
                    margin: { left: margin, right: margin },
                });

                return (doc.lastAutoTable && doc.lastAutoTable.finalY ? doc.lastAutoTable.finalY : y) + 10;
            }

            function downloadPdf(tab) {
                const jsPdfNs = window.jspdf;
                if (!jsPdfNs || !jsPdfNs.jsPDF) {
                    alert('PDF library failed to load. Please refresh and try again.');
                    return;
                }

                switchTab(tab);

                const doc = new jsPdfNs.jsPDF({ orientation: 'portrait', unit: 'mm', format: 'a4' });
                const margin = 14;
                let y = 16;

                doc.setFont('helvetica', 'bold');
                doc.setFontSize(16);
                doc.setTextColor(33, 45, 62);
                doc.text('Tanseeq DMS Report', margin, y);
                y += 8;

                doc.setFont('helvetica', 'normal');
                doc.setFontSize(11);
                doc.text('Report type: ' + tabTitle(tab), margin, y);
                y += 6;
                doc.setFontSize(10);
                doc.setTextColor(71, 85, 105);
                doc.text('Generated at: ' + new Date().toLocaleString(), margin, y);
                y += 8;

                doc.setTextColor(33, 45, 62);
                doc.setFont('helvetica', 'bold');
                doc.text('Filters', margin, y);
                y += 5;
                doc.setFont('helvetica', 'normal');
                const filters = [
                    'Entity: ' + reportMeta.entityLabel,
                    'Project: ' + reportMeta.projectLabel,
                    'Category: ' + reportMeta.mainFolder,
                    'Folder: ' + reportMeta.documentType,
                    'Date from: ' + reportMeta.dateFrom,
                    'Date to: ' + reportMeta.dateTo,
                ];
                if (tab === 'category' && reportMeta.selectedProjectId > 0) {
                    filters.splice(2, 0,
                        'Project Manager: ' + (reportMeta.projectManager || '—'),
                        'DC: ' + (reportMeta.documentController || '—')
                    );
                }
                filters.forEach(function (line) {
                    doc.text(line, margin, y);
                    y += 5;
                });

                if (tab === 'category' && reportMeta.selectedProjectId > 0) {
                    y += 2;
                    doc.setFont('helvetica', 'bold');
                    doc.setFontSize(12);
                    doc.setTextColor(33, 45, 62);
                    doc.text('Project document count: ' + Number(reportMeta.categoryTabTotal).toLocaleString(), margin, y);
                    y += 8;
                    doc.setFontSize(10);
                } else {
                    y += 3;
                }

                y = addBreakdownTable(
                    doc,
                    tab === 'category' ? 'Folder breakdown' : 'Breakdown',
                    tableRowsForTab(tab),
                    totalForTab(tab),
                    totalLabelForTab(tab),
                    y
                );

                const today = new Date().toISOString().slice(0, 10);
                doc.save('dashboard-' + tab + '-report-' + today + '.pdf');
            }

            document.querySelectorAll('.dash-tab').forEach((button) => {
                button.addEventListener('click', () => {
                    const tab = button.dataset.tab;
                    document.getElementById('filter_tab').value = tab;

                    if (tab === 'entity') {
                        document.getElementById('entity_id').value = '';
                        document.getElementById('project_id').value = '';
                        document.getElementById('main_folder').value = '';
                        document.getElementById('document_type').value = '';
                        document.getElementById('dash-filter-form').submit();
                        return;
                    }

                    if (tab === 'project') {
                        const projectEntitySelect = document.getElementById('project_entity_select');
                        document.getElementById('entity_id').value = projectEntitySelect ? projectEntitySelect.value : '';
                        document.getElementById('project_id').value = '';
                        document.getElementById('main_folder').value = '';
                        document.getElementById('document_type').value = '';
                        document.getElementById('dash-filter-form').submit();
                        return;
                    }

                    if (tab === 'category') {
                        const categoryEntitySelect = document.getElementById('category_entity_select');
                        const categoryProjectSelect = document.getElementById('category_project_select');
                        const categoryMainFolderSelect = document.getElementById('category_main_folder_select');
                        const categoryDocumentTypeSelect = document.getElementById('category_document_type_select');
                        document.getElementById('entity_id').value = categoryEntitySelect ? categoryEntitySelect.value : '';
                        document.getElementById('project_id').value = categoryProjectSelect ? categoryProjectSelect.value : '';
                        document.getElementById('main_folder').value = categoryMainFolderSelect ? categoryMainFolderSelect.value : '';
                        document.getElementById('document_type').value = categoryDocumentTypeSelect ? categoryDocumentTypeSelect.value : '';
                        document.getElementById('dash-filter-form').submit();
                        return;
                    }

                    switchTab(tab);
                });
            });

            document.querySelectorAll('[data-pdf-tab]').forEach(function (button) {
                button.addEventListener('click', function () {
                    downloadPdf(button.getAttribute('data-pdf-tab') || activeTab);
                });
            });

            switchTab(activeTab);
        })();
    </script>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var projectsByEntity = @json($projectsByEntity);
            var folderTree = @json($folderTree);
            var filterForm = document.getElementById('dash-filter-form');
            var entityInput = document.getElementById('entity_id');
            var projectInput = document.getElementById('project_id');
            var mainFolderInput = document.getElementById('main_folder');
            var documentTypeInput = document.getElementById('document_type');
            var tabInput = document.getElementById('filter_tab');

            var projectEntitySelect = document.getElementById('project_entity_select');
            var categoryEntitySelect = document.getElementById('category_entity_select');
            var categoryProjectSelect = document.getElementById('category_project_select');
            var categoryMainFolderSelect = document.getElementById('category_main_folder_select');
            var categoryDocumentTypeSelect = document.getElementById('category_document_type_select');
            var categoryContactsWrap = document.getElementById('category-project-contacts');
            var categoryProjectManager = document.getElementById('category_project_manager');
            var categoryDocumentController = document.getElementById('category_document_controller');

            function submitTabFilters(tab) {
                tabInput.value = tab;
                filterForm.submit();
            }

            function syncHiddenFromCategoryFilters() {
                entityInput.value = categoryEntitySelect ? categoryEntitySelect.value : '';
                projectInput.value = categoryProjectSelect ? categoryProjectSelect.value : '';
                mainFolderInput.value = categoryMainFolderSelect ? categoryMainFolderSelect.value : '';
                documentTypeInput.value = categoryDocumentTypeSelect ? categoryDocumentTypeSelect.value : '';
            }

            function updateCategoryProjectContacts() {
                if (!categoryContactsWrap || !categoryProjectSelect) return;

                var entityId = categoryEntitySelect ? categoryEntitySelect.value : '';
                var projectId = categoryProjectSelect.value;
                var projects = projectsByEntity[entityId] || [];
                var project = projects.find(function (row) {
                    return String(row.id) === String(projectId);
                });

                if (!projectId || !project) {
                    categoryContactsWrap.style.display = 'none';
                    if (categoryProjectManager) categoryProjectManager.value = '—';
                    if (categoryDocumentController) categoryDocumentController.value = '—';
                    return;
                }

                categoryContactsWrap.style.display = 'flex';
                if (categoryProjectManager) {
                    categoryProjectManager.value = project.project_manager || '—';
                }
                if (categoryDocumentController) {
                    categoryDocumentController.value = project.document_controller || '—';
                }
            }

            function renderCategoryProjects() {
                if (!categoryProjectSelect || !categoryEntitySelect) return;

                var entityId = categoryEntitySelect.value;
                var projects = projectsByEntity[entityId] || [];
                var currentProjectId = projectInput.value;
                categoryProjectSelect.innerHTML = '';

                var placeholder = document.createElement('option');
                placeholder.value = '';
                placeholder.textContent = 'All projects';
                categoryProjectSelect.appendChild(placeholder);

                if (!entityId) {
                    categoryProjectSelect.disabled = true;
                    updateCategoryProjectContacts();
                    return;
                }

                categoryProjectSelect.disabled = false;
                projects.forEach(function (project) {
                    var option = document.createElement('option');
                    option.value = String(project.id);
                    option.textContent = project.label;
                    if (String(project.id) === String(currentProjectId)) {
                        option.selected = true;
                    }
                    categoryProjectSelect.appendChild(option);
                });

                updateCategoryProjectContacts();
            }

            function renderCategoryFolders() {
                if (!categoryDocumentTypeSelect || !categoryMainFolderSelect) return;

                var mainFolder = categoryMainFolderSelect.value;
                var currentType = documentTypeInput.value;
                categoryDocumentTypeSelect.innerHTML = '';

                var placeholder = document.createElement('option');
                placeholder.value = '';
                placeholder.textContent = 'All folders';
                categoryDocumentTypeSelect.appendChild(placeholder);

                if (!mainFolder) {
                    categoryDocumentTypeSelect.disabled = true;
                    return;
                }

                categoryDocumentTypeSelect.disabled = false;
                (folderTree[mainFolder] || []).forEach(function (subfolder) {
                    var option = document.createElement('option');
                    option.value = subfolder;
                    option.textContent = subfolder;
                    if (subfolder === currentType) {
                        option.selected = true;
                    }
                    categoryDocumentTypeSelect.appendChild(option);
                });
            }

            if (projectEntitySelect) {
                projectEntitySelect.addEventListener('change', function () {
                    entityInput.value = projectEntitySelect.value;
                    projectInput.value = '';
                    mainFolderInput.value = '';
                    documentTypeInput.value = '';
                    submitTabFilters('project');
                });
            }

            if (categoryEntitySelect) {
                categoryEntitySelect.addEventListener('change', function () {
                    projectInput.value = '';
                    documentTypeInput.value = '';
                    renderCategoryProjects();
                    syncHiddenFromCategoryFilters();
                    submitTabFilters('category');
                });
            }

            if (categoryProjectSelect) {
                categoryProjectSelect.addEventListener('change', function () {
                    updateCategoryProjectContacts();
                    syncHiddenFromCategoryFilters();
                    submitTabFilters('category');
                });
            }

            if (categoryMainFolderSelect) {
                categoryMainFolderSelect.addEventListener('change', function () {
                    documentTypeInput.value = '';
                    renderCategoryFolders();
                    syncHiddenFromCategoryFilters();
                    submitTabFilters('category');
                });
            }

            if (categoryDocumentTypeSelect) {
                categoryDocumentTypeSelect.addEventListener('change', function () {
                    syncHiddenFromCategoryFilters();
                    submitTabFilters('category');
                });
            }

            renderCategoryProjects();
            renderCategoryFolders();
        });
    </script>
@endsection
