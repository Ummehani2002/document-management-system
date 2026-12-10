@extends('layouts.app')

@section('content')

<div class="dms-search-layout">
<div class="dms-search-chrome">
<div class="dms-search-title-row">
    <h2>Search Documents</h2>
    @if(!empty($needsReviewCount))
        <a
            class="dms-search-review-link"
            href="{{ route('documents.search', array_filter(['needs_review' => 1, 'entity_id' => $entityId ?? $currentEntityId ?? null, 'project_id' => request('project_id') ?: null])) }}"
        >
            {{ !empty($needsReviewOnly) ? 'Showing needs review' : ((int) $needsReviewCount).' need review' }}
        </a>
    @endif
</div>

<style>
    .dms-search-layout {
        display: flex;
        flex-direction: column;
        flex: 1 1 auto;
        min-height: 0;
        height: 100%;
    }

    .dms-search-chrome {
        flex: 0 0 auto;
    }

    .dms-search-title-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        margin: 0 0 10px;
        padding: 0;
        border: none;
    }

    .dms-search-title-row h2 {
        margin: 0;
        font-size: 1.35rem;
        font-weight: 700;
        letter-spacing: -0.025em;
        color: #0f172a;
        line-height: 1.2;
    }

    .dms-search-review-link {
        flex: 0 0 auto;
        font-size: 0.8rem;
        font-weight: 600;
        color: #1d4ed8;
        text-decoration: none;
        white-space: nowrap;
    }

    .dms-search-review-link:hover {
        text-decoration: underline;
    }

    .dms-search-chrome .search-form {
        margin: 0 0 8px;
        padding: 10px 12px;
        background: #faf9f8;
        border: 1px solid #edebe9;
        border-radius: 6px;
        box-shadow: none;
    }

    .dms-search-chrome .search-form > div {
        margin-bottom: 0 !important;
        gap: 10px !important;
        align-items: flex-end !important;
    }

    .dms-search-chrome .search-form label {
        color: #605e5c;
        font-size: 0.72rem;
        font-weight: 600;
        letter-spacing: 0.01em;
        margin-bottom: 3px !important;
    }

    .dms-search-chrome .search-form input[type="text"],
    .dms-search-chrome .search-form select {
        border: 1px solid #c8c6c4 !important;
        border-radius: 4px !important;
        background: #fff !important;
        color: #201f1e;
        font-size: 0.84rem;
        min-height: 32px;
        padding: 6px 10px !important;
        margin: 0 !important;
        box-shadow: none !important;
    }

    .dms-search-chrome .search-form input[type="text"]:focus,
    .dms-search-chrome .search-form select:focus {
        outline: none;
        border-color: #2563eb !important;
        box-shadow: 0 0 0 1px #2563eb !important;
    }

    .dms-search-chrome .search-form button[type="submit"] {
        border-radius: 8px;
        padding: 7px 16px;
        margin: 0 !important;
        font-weight: 600;
        background: #0b1f3a;
        min-height: 32px;
    }

    .dms-search-chrome .search-form button[type="submit"]:hover {
        background: #163a66;
    }

    .dms-search-chrome .search-form .dms-search-submit-wrap {
        flex: 0 0 auto !important;
        min-width: auto !important;
        width: auto !important;
    }

    .dms-search-body {
        flex: 1 1 auto;
        min-height: 0;
        display: flex;
        flex-direction: column;
        gap: 8px;
    }

    .dms-search-results-panel {
        flex: 1 1 auto;
        min-height: 0;
        display: flex;
        flex-direction: column;
        gap: 8px;
    }

    .dms-search-results-panel > section {
        flex: 1 1 auto;
        min-height: 0;
        display: flex;
        flex-direction: column;
        gap: 8px;
    }

    .dms-search-count {
        flex: 0 0 auto;
        font-size: 0.78rem;
        color: #605e5c;
        padding: 0 2px;
        margin-top: 2px;
    }

    .dms-search-body .bulk-toolbar {
        margin-bottom: 0;
        padding: 8px 10px;
        background: #f3f2f1;
        border: none;
        border-radius: 6px;
        gap: 6px;
    }

    .dms-search-body .bulk-toolbar button {
        border: 1px solid transparent;
        background: transparent;
        border-radius: 4px;
        padding: 6px 10px;
        color: #201f1e;
        font-size: 0.82rem;
        font-weight: 500;
    }

    .dms-search-body .bulk-toolbar button:hover:not(:disabled) {
        background: #fff;
        border-color: #e1dfdd;
    }

    .dms-search-body .bulk-toolbar .bulk-toolbar-delete {
        color: #a4262c;
        border-color: transparent;
    }

    .dms-search-body .bulk-toolbar-count {
        font-size: 0.82rem;
        color: #201f1e;
    }

    .dms-grid-wrap.dms-search-results {
        flex: 1 1 auto;
        min-height: 0;
        max-height: none;
        overflow: auto;
        overscroll-behavior: contain;
        border: 1px solid #edebe9;
        border-radius: 8px;
        box-shadow: none;
        background: #fff;
    }

    .dms-grid-table.dms-search-grid {
        min-width: 2300px;
        width: 100%;
        table-layout: fixed;
        border-collapse: separate;
        border-spacing: 0;
    }

    .dms-search-grid th,
    .dms-search-grid td {
        border: none !important;
        border-bottom: 1px solid #f3f2f1 !important;
        background-clip: padding-box;
    }

    .dms-search-grid thead th {
        position: sticky;
        top: 0;
        z-index: 6;
        background: #f8fafc !important;
        color: #334155 !important;
        font-size: 0.8rem;
        font-weight: 600;
        letter-spacing: 0;
        text-transform: none;
        padding: 8px 10px;
        box-shadow: inset 0 -1px 0 #e2e8f0;
        vertical-align: middle;
    }

    /* Header triggers must NOT inherit global navy .main-content button styles */
    .main-content .dms-search-grid thead th .dms-col-menu-trigger,
    .dms-search-grid thead th .dms-col-menu-trigger,
    .main-content .dms-col-menu-trigger {
        background: transparent !important;
        color: #334155 !important;
        border: none !important;
        box-shadow: none !important;
        padding: 4px 6px !important;
        border-radius: 4px !important;
        font-weight: 600 !important;
        font-size: inherit !important;
        letter-spacing: inherit !important;
        text-transform: none !important;
        min-height: 0 !important;
    }

    .main-content .dms-search-grid thead th .dms-col-menu-trigger:hover,
    .dms-search-grid thead th .dms-col-menu-trigger:hover,
    .main-content .dms-col-menu-trigger:hover,
    .main-content .dms-search-grid thead th .dms-col-menu-trigger[aria-expanded="true"],
    .dms-search-grid thead th .dms-col-menu-trigger[aria-expanded="true"] {
        background: #e2e8f0 !important;
        color: #0f172a !important;
        box-shadow: none !important;
    }

    .main-content .dms-search-grid thead th .dms-col-menu-trigger.is-active,
    .dms-search-grid thead th .dms-col-menu-trigger.is-active {
        background: #eff6ff !important;
        color: #1d4ed8 !important;
        box-shadow: none !important;
    }

    .dms-search-grid thead th:has(.dms-col-filter-menu.is-open) {
        z-index: 12;
    }

    .dms-search-grid thead th.dms-col-filterable.is-active,
    .dms-search-grid thead th:has(.dms-col-menu-trigger.is-active) {
        background: #eff6ff !important;
        color: #1d4ed8 !important;
    }

    .dms-search-grid tbody td {
        padding: 10px 14px;
        vertical-align: middle;
        color: #323130;
        font-size: 0.875rem;
        line-height: 1.35;
        background: #fff !important;
    }

    .dms-search-grid tbody tr:hover td,
    .dms-search-grid tbody tr.bulk-row-selected > td {
        background: #f3f2f1 !important;
    }

    .dms-search-grid tbody tr:hover td:first-child,
    .dms-search-grid tbody tr.bulk-row-selected > td:first-child {
        box-shadow: inset 3px 0 0 #2563eb;
    }

    .dms-search-grid .col-name {
        width: 18%;
        min-width: 300px;
    }

    .dms-search-grid .col-reference {
        width: 12%;
        min-width: 200px;
    }

    .dms-search-grid .col-revision {
        width: 5%;
        min-width: 90px;
    }

    .dms-search-grid .col-subject {
        width: 28%;
        min-width: 420px;
    }

    .dms-search-grid .col-folder {
        width: 9%;
        min-width: 140px;
    }

    .dms-search-grid .col-project {
        width: 14%;
        min-width: 220px;
    }

    .dms-search-grid .col-modified {
        width: 9%;
        min-width: 140px;
    }

    .dms-search-grid .col-modified-by {
        width: 9%;
        min-width: 130px;
    }

    .dms-search-grid .dms-file-cell {
        align-items: center;
        gap: 10px;
    }

    .dms-search-grid .dms-file-icon {
        min-width: 28px;
        height: 28px;
        border-radius: 4px;
        font-size: 0.58rem;
    }

    .dms-search-grid .dms-file-cell a {
        color: #0f172a;
        text-decoration: none;
        font-weight: 500;
    }

    .dms-search-grid .dms-file-cell a:hover {
        color: #1d4ed8;
        text-decoration: underline;
    }

    .dms-file-missing {
        color: #b91c1c;
        font-size: 0.78rem;
        margin-top: 4px;
        font-weight: 500;
    }

    .dms-search-grid .dms-file-cell > span:last-child,
    .dms-search-grid .col-project,
    .dms-search-grid .col-reference {
        overflow-wrap: anywhere;
        word-break: break-word;
    }

    .dms-search-grid .dms-file-cell > span:last-child {
        display: -webkit-box;
        -webkit-box-orient: vertical;
        -webkit-line-clamp: 2;
        overflow: hidden;
    }

    /* Autofit Subject: show full text, wrap naturally */
    .dms-search-grid .doc-subject-cell,
    .dms-search-grid td.col-subject {
        white-space: normal;
        overflow: visible;
        text-overflow: unset;
        overflow-wrap: break-word;
        word-break: break-word;
        line-height: 1.4;
    }

    .dms-search-grid th.align-left,
    .dms-search-grid td.align-left {
        text-align: left !important;
    }

    .dms-search-grid th.align-center,
    .dms-search-grid td.align-center {
        text-align: center !important;
    }

    .dms-search-grid th.align-right,
    .dms-search-grid td.align-right {
        text-align: right !important;
    }

    .dms-search-grid th.align-center .dms-col-menu-trigger,
    .dms-search-grid th.align-right .dms-col-menu-trigger {
        width: 100%;
    }

    .dms-search-grid th.align-center .dms-col-menu-trigger {
        justify-content: center;
    }

    .dms-search-grid th.align-right .dms-col-menu-trigger {
        justify-content: flex-end;
    }

    .dms-search-grid tbody tr[id^="preview-row-"] td {
        background: #faf9f8 !important;
        box-shadow: none !important;
    }

    .dms-col-filterable {
        position: relative;
    }

    .dms-col-menu-trigger {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        max-width: 100%;
        margin: 0;
        padding: 4px 6px;
        border: none;
        border-radius: 4px;
        background: transparent;
        color: inherit;
        font: inherit;
        font-weight: inherit;
        text-transform: inherit;
        letter-spacing: inherit;
        cursor: pointer;
        text-align: left;
    }

    .dms-col-menu-trigger:hover,
    .dms-col-menu-trigger[aria-expanded="true"],
    .dms-col-menu-trigger.is-active {
        background: #f3f2f1;
        color: #201f1e;
    }

    .dms-col-menu-trigger.is-active {
        color: #1d4ed8;
        background: #eff6ff;
    }

    .dms-col-menu-label {
        min-width: 0;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .dms-col-sort-badge {
        flex: 0 0 auto;
        font-size: 0.75rem;
        line-height: 1;
    }

    .dms-col-chevron {
        flex: 0 0 auto;
        width: 12px;
        height: 12px;
        opacity: 0.55;
    }

    .dms-col-filter-menu {
        display: none;
        position: absolute;
        top: calc(100% + 2px);
        left: 0;
        z-index: 20;
        width: 220px;
        padding: 6px 0;
        background: #0b1f3a;
        border: 1px solid #163a66;
        border-radius: 8px;
        box-shadow: 0 6.4px 14.4px rgba(0, 0, 0, 0.22), 0 1.2px 3.6px rgba(0, 0, 0, 0.16);
        text-align: left;
        font-weight: 400;
        text-transform: none;
        letter-spacing: normal;
        color: #fff;
    }

    .dms-col-filter-menu.is-open {
        display: block;
    }

    .dms-col-menu-item,
    .main-content .dms-col-menu-item,
    .main-content button.dms-col-menu-item {
        display: block;
        width: 100%;
        margin: 0;
        padding: 8px 14px !important;
        border: none !important;
        border-radius: 0 !important;
        background: transparent !important;
        color: #fff !important;
        font-size: 0.85rem !important;
        font-weight: 500 !important;
        text-align: left;
        cursor: pointer;
        box-shadow: none !important;
    }

    .dms-col-menu-item:hover,
    .main-content .dms-col-menu-item:hover,
    .main-content button.dms-col-menu-item:hover {
        background: #163a66 !important;
        color: #fff !important;
        box-shadow: none !important;
    }

    .dms-col-menu-divider {
        height: 1px;
        margin: 6px 0;
        background: rgba(255, 255, 255, 0.18);
    }

    .dms-col-menu-section-label {
        padding: 6px 14px 4px;
        font-size: 0.72rem;
        font-weight: 600;
        color: rgba(255, 255, 255, 0.72);
        text-transform: uppercase;
        letter-spacing: 0.02em;
    }

    .dms-col-filter-label {
        display: block;
        margin: 0 14px 6px;
        font-size: 0.75rem;
        color: rgba(255, 255, 255, 0.8);
    }

    .dms-col-filter-menu input {
        width: calc(100% - 28px);
        box-sizing: border-box;
        margin: 0 14px 10px;
        padding: 6px 8px;
        border: 1px solid rgba(255, 255, 255, 0.28);
        border-radius: 4px;
        background: #fff;
        color: #0f172a;
        font-size: 0.85rem;
    }

    .dms-col-filter-menu input:focus {
        outline: none;
        border-color: #93c5fd;
    }

    .dms-col-filter-actions {
        display: flex;
        justify-content: flex-end;
        gap: 8px;
        padding: 0 14px 8px;
    }

    .dms-col-filter-actions button,
    .main-content .dms-col-filter-actions button {
        margin: 0;
        padding: 4px 12px !important;
        border-radius: 4px !important;
        font-size: 0.8rem;
        cursor: pointer;
        box-shadow: none !important;
    }

    .dms-col-filter-actions .dms-filter-clear,
    .main-content .dms-col-filter-actions .dms-filter-clear {
        background: transparent !important;
        border: 1px solid rgba(255, 255, 255, 0.35) !important;
        color: #fff !important;
    }

    .dms-col-filter-actions .dms-filter-apply,
    .main-content .dms-col-filter-actions .dms-filter-apply {
        background: #2563eb !important;
        border: 1px solid #2563eb !important;
        color: #fff !important;
    }

    .doc-actions-menu {
        position: relative;
        display: inline-block;
    }

    .doc-actions-trigger {
        background: transparent;
        border: 1px solid transparent;
        color: #605e5c;
        width: 32px;
        height: 32px;
        padding: 0;
        border-radius: 4px;
        font-size: 1.1rem;
        line-height: 1;
        cursor: pointer;
    }

    .doc-actions-trigger:hover {
        background: #fff;
        border-color: #e1dfdd;
        color: #201f1e;
    }

    .doc-actions-dropdown {
        position: absolute;
        right: 0;
        top: calc(100% + 4px);
        min-width: 140px;
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 8px;
        box-shadow: 0 8px 24px rgba(15, 23, 42, 0.12);
        z-index: 30;
        overflow: hidden;
    }

    .doc-actions-dropdown button,
    .doc-actions-dropdown a,
    .doc-actions-dropdown .doc-actions-delete-btn {
        display: block;
        width: 100%;
        text-align: left;
        padding: 10px 14px;
        border: none;
        background: #fff;
        color: #1e293b;
        font-size: 0.85rem;
        text-decoration: none;
        cursor: pointer;
        box-sizing: border-box;
    }

    .doc-actions-dropdown button:hover,
    .doc-actions-dropdown a:hover,
    .doc-actions-dropdown .doc-actions-delete-btn:hover {
        background: #f8fafc;
    }

    .doc-actions-dropdown .doc-actions-delete-btn {
        color: #b91c1c;
    }

    .doc-actions-dropdown form {
        margin: 0;
    }

    .preview-loading {
        margin: 0 0 10px;
        padding: 10px 12px;
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 6px;
        color: #475569;
        font-size: 0.85rem;
    }

    .preview-frame {
        width: 100%;
        height: 75vh;
        border: 1px solid #cbd5e1;
        border-radius: 6px;
        background: #fff;
    }

    .share-modal {
        position: fixed;
        inset: 0;
        z-index: 1000;
        display: none;
        align-items: center;
        justify-content: center;
        padding: 20px;
    }

    .share-modal.is-open {
        display: flex;
    }

    .versions-modal {
        position: fixed;
        inset: 0;
        z-index: 1000;
        display: none;
        align-items: center;
        justify-content: center;
        padding: 20px;
    }

    .versions-modal.is-open {
        display: flex;
    }

    .versions-modal-card {
        position: relative;
        width: 100%;
        max-width: 720px;
        max-height: 80vh;
        overflow: hidden;
        display: flex;
        flex-direction: column;
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 14px;
        box-shadow: 0 24px 60px -24px rgba(15, 23, 42, 0.45);
        padding: 24px 24px 20px;
    }

    .versions-modal-card h3 {
        margin: 0 0 6px;
        font-size: 1.15rem;
        color: #0b1f3a;
    }

    .versions-modal-file {
        margin: 0 0 8px;
        color: #64748b;
        font-size: 0.88rem;
        word-break: break-word;
    }

    .versions-modal-help {
        margin: 0 0 14px;
        color: #64748b;
        font-size: 0.82rem;
        line-height: 1.45;
    }

    .versions-modal-body {
        overflow-y: auto;
        margin-bottom: 16px;
    }

    .versions-modal-empty {
        color: #64748b;
        margin: 0;
        padding: 8px 0;
    }

    .versions-modal-actions {
        display: flex;
        justify-content: flex-end;
        gap: 10px;
    }

    .share-modal-backdrop {
        position: absolute;
        inset: 0;
        background: rgba(15, 23, 42, 0.55);
    }

    .share-modal-card {
        position: relative;
        width: 100%;
        max-width: 480px;
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 14px;
        box-shadow: 0 24px 60px -24px rgba(15, 23, 42, 0.45);
        padding: 24px 24px 20px;
        animation: shareModalIn 0.2s ease-out;
    }

    @keyframes shareModalIn {
        from { opacity: 0; transform: translateY(12px) scale(0.98); }
        to { opacity: 1; transform: translateY(0) scale(1); }
    }

    .share-modal-card h3 {
        margin: 0 0 6px;
        font-size: 1.15rem;
        color: #0b1f3a;
    }

    .share-modal-file {
        margin: 0 0 18px;
        color: #64748b;
        font-size: 0.88rem;
        word-break: break-word;
    }

    .share-modal-field {
        margin-bottom: 14px;
    }

    .share-email-wrap {
        position: relative;
    }

    .share-email-suggestions {
        position: absolute;
        left: 0;
        right: 0;
        top: calc(100% + 4px);
        z-index: 20;
        background: #fff;
        border: 1px solid #d1d5db;
        border-radius: 4px;
        box-shadow: 0 8px 24px rgba(15, 23, 42, 0.18);
        max-height: 320px;
        overflow-y: auto;
        display: none;
        padding: 4px 0;
    }

    .share-email-suggestions.is-open {
        display: block;
    }

    .share-email-suggestions-section {
        padding: 6px 12px 4px;
        color: #0f6cbd;
        font-size: 0.78rem;
        font-weight: 600;
        line-height: 1.3;
    }

    .share-email-suggestion {
        display: flex;
        align-items: center;
        gap: 10px;
        width: 100%;
        padding: 6px 12px;
        border: 1px solid transparent;
        background: #fff;
        text-align: left;
        cursor: pointer;
        font: inherit;
        box-sizing: border-box;
    }

    .share-email-suggestion:hover,
    .share-email-suggestion.is-active {
        background: #f3f2f1;
        border-color: #c8c6c4;
    }

    .share-email-suggestion-avatar {
        flex: 0 0 32px;
        width: 32px;
        height: 32px;
        border-radius: 50%;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        color: #fff;
        font-size: 0.72rem;
        font-weight: 600;
        letter-spacing: 0.02em;
    }

    .share-email-suggestion-body {
        min-width: 0;
        flex: 1;
    }

    .share-email-suggestion-name {
        display: block;
        color: #1e293b;
        font-size: 0.88rem;
        line-height: 1.25;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .share-email-suggestion-email {
        display: block;
        color: #64748b;
        font-size: 0.78rem;
        line-height: 1.25;
        margin-top: 1px;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .share-email-suggestions-empty {
        padding: 10px 12px;
        color: #64748b;
        font-size: 0.82rem;
    }

    .share-modal-field label {
        display: block;
        margin-bottom: 6px;
        color: #334155;
        font-size: 0.85rem;
    }

    .share-modal-field input,
    .share-modal-field textarea {
        width: 100%;
        padding: 10px 12px;
        border: 1px solid #cbd5e1;
        border-radius: 8px;
        font: inherit;
        box-sizing: border-box;
    }

    .share-modal-field textarea {
        resize: vertical;
        min-height: 84px;
    }

    .share-modal-from {
        margin: 0 0 18px;
        padding: 10px 12px;
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 8px;
        color: #475569;
        font-size: 0.82rem;
    }

    .share-modal-error {
        margin: 0 0 14px;
        padding: 10px 12px;
        background: #fef2f2;
        border: 1px solid #fecaca;
        color: #b91c1c;
        border-radius: 8px;
        font-size: 0.84rem;
    }

    .share-modal-actions {
        display: flex;
        justify-content: flex-end;
        gap: 10px;
    }

    .share-modal-actions button {
        padding: 10px 16px;
        border-radius: 8px;
        font: inherit;
        cursor: pointer;
    }

    .share-modal-cancel {
        background: #fff;
        border: 1px solid #cbd5e1;
        color: #334155;
    }

    .share-modal-send {
        background: #0b1f3a;
        border: 1px solid #0b1f3a;
        color: #fff;
    }

    .share-modal-send:disabled {
        opacity: 0.6;
        cursor: wait;
    }

    .dms-project-picker {
        position: relative;
        min-width: 0;
    }

    .dms-project-picker-native {
        position: absolute !important;
        width: 1px !important;
        height: 1px !important;
        margin: 0 !important;
        padding: 0 !important;
        border: 0 !important;
        opacity: 0 !important;
        pointer-events: none !important;
        overflow: hidden !important;
    }

    button.dms-project-picker-btn {
        position: relative;
        display: block;
        width: 100%;
        margin: 0;
        padding: 8px 28px 8px 12px;
        box-sizing: border-box;
        background: #fff;
        color: #201f1e;
        border: 1px solid #8a8886;
        border-radius: 6px;
        font-weight: 400;
        font-size: 0.9rem;
        line-height: 1.3;
        text-align: left;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        cursor: pointer;
    }

    button.dms-project-picker-btn:hover,
    button.dms-project-picker-btn[aria-expanded="true"] {
        background: #fff;
        color: #201f1e;
        border-color: #0078d4;
    }

    button.dms-project-picker-btn::after {
        content: "";
        position: absolute;
        right: 12px;
        top: 50%;
        margin-top: -2px;
        border-left: 4px solid transparent;
        border-right: 4px solid transparent;
        border-top: 5px solid #605e5c;
    }

    .dms-project-picker-menu {
        position: absolute;
        z-index: 40;
        top: calc(100% + 2px);
        left: 0;
        max-height: 280px;
        overflow: auto;
        background: #fff;
        border: 1px solid #8a8886;
        border-radius: 4px;
        box-shadow: 0 8px 24px rgba(0, 0, 0, 0.16);
        padding: 4px 0;
    }

    .dms-project-picker-option {
        display: block;
        width: 100%;
        box-sizing: border-box;
        margin: 0;
        padding: 8px 12px;
        background: #fff;
        color: #201f1e;
        text-align: left;
        font-size: 0.85rem;
        font-weight: 400;
        line-height: 1.35;
        white-space: normal;
        overflow-wrap: anywhere;
        cursor: pointer;
    }

    .dms-project-picker-option:hover,
    .dms-project-picker-option.is-selected {
        background: #0078d4;
        color: #fff;
    }
</style>
@if(session('success'))
    <div class="success">{{ session('success') }}</div>
@endif
@if(empty($fromSidebar) || empty(request('project_id')) || empty(request('document_type')))

@endif
@if(!empty($needsProjectSelection))
    <form method="GET" action="{{ route('documents.search') }}" class="search-form">
        <input type="hidden" name="from_sidebar" value="1">
        <input type="hidden" name="main_folder" value="{{ request('main_folder') }}">
        @if(request('document_type'))
            <input type="hidden" name="document_type" value="{{ request('document_type') }}">
        @endif
        <div class="card" style="max-width: 520px;">
            @if(($entities ?? collect())->isEmpty())
                <p style="margin: 0; color: #64748b;">
                    No entities or projects have documents in
                    <strong>{{ request('document_type') ?: request('main_folder') }}</strong>.
                </p>
            @else
            <label for="entity_id" style="display: block; margin-bottom: 4px; font-weight: 500;">Entity </label>
            <select name="entity_id" id="entity_id" required style="width: 100%; padding: 8px 12px; margin-bottom: 12px;" @if(!empty($currentEntityId)) disabled @endif>
                <option value="">Select entity</option>
                @foreach($entities ?? [] as $e)
                    <option value="{{ $e->id }}" {{ (int) ($entityId ?? request('entity_id')) === (int) $e->id ? 'selected' : '' }}>{{ $e->name }}</option>
                @endforeach
            </select>
            @if(!empty($currentEntityId))
                <input type="hidden" name="entity_id" value="{{ $currentEntityId }}">
            @endif

            <label for="project_id" style="display: block; margin-bottom: 4px; font-weight: 500;">Project</label>
            <select name="project_id" id="project_id" required style="width: 100%; padding: 8px 12px;">
                <option value="">Select project</option>
                @foreach($projects ?? [] as $p)
                    <option
                        value="{{ $p->id }}"
                        data-entity="{{ $p->entity_id }}"
                        {{ (int) request('project_id') === $p->id ? 'selected' : '' }}
                    >
                        {{ $p->project_number }} — {{ $p->project_name }}
                    </option>
                @endforeach
            </select>
            <p style="margin: 10px 0 0; color: #64748b; font-size: 0.86rem;">
                @if(request('document_type'))
                    Document Type: <strong>{{ request('document_type') }}</strong>
                @elseif(request('main_folder'))
                    Category: <strong>{{ request('main_folder') }}</strong> (all subfolders)
                @endif
            </p>
            <button type="submit" style="margin-top: 12px;">View Files</button>
            @endif
        </div>
    </form>

    @if(!($entities ?? collect())->isEmpty())
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var entitySelect = document.getElementById('entity_id');
            var projectSelect = document.getElementById('project_id');
            if (!entitySelect || !projectSelect) return;

            var selectedProjectId = projectSelect.value;
            var allProjects = Array.from(projectSelect.querySelectorAll('option[data-entity]')).map(function (option) {
                return {
                    value: option.value,
                    entityId: option.getAttribute('data-entity'),
                    label: option.textContent
                };
            });

            function projectMatchesEntity(selectedEntityId, projectEntityAttr) {
                if (!selectedEntityId) {
                    return true;
                }
                return String(selectedEntityId) === String(projectEntityAttr || '');
            }

            function filterProjects() {
                var entityId = entitySelect.value;
                projectSelect.innerHTML = '<option value="">Select project</option>';
                allProjects.forEach(function (project) {
                    if (!projectMatchesEntity(entityId, project.entityId)) return;
                    var option = document.createElement('option');
                    option.value = project.value;
                    option.textContent = project.label;
                    if (project.value === selectedProjectId) {
                        option.selected = true;
                    }
                    projectSelect.appendChild(option);
                });
            }

            entitySelect.addEventListener('change', function () {
                selectedProjectId = '';
                filterProjects();
            });

            filterProjects();
        });
    </script>
    @endif
@else
    @if(!empty($fromSidebar) && request('project_id') && (request('document_type') || request('main_folder')))
    @else
        <form method="GET" action="{{ route('documents.search') }}" class="search-form">
            @if(!empty($fromSidebar))
                <input type="hidden" name="from_sidebar" value="1">
                @if(request('main_folder'))
                    <input type="hidden" name="main_folder" value="{{ request('main_folder') }}">
                @endif
                @if(request('document_type'))
                    <input type="hidden" name="document_type" value="{{ request('document_type') }}">
                @endif
            @endif
            <div style="display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; margin-bottom: 16px;">
                <div style="flex: 1 1 180px; min-width: 160px;">
                    <label for="keyword" style="display: block; margin-bottom: 4px; font-weight: 500;">Keyword</label>
                    <input type="text" name="keyword" id="keyword" placeholder="Search in text..." value="{{ old('keyword', $keyword ?? '') }}" style="width: 100%; padding: 8px 12px; box-sizing: border-box; margin: 0;">
                </div>
                <div style="flex: 1 1 150px; min-width: 140px;">
                    <label for="entity_id" style="display: block; margin-bottom: 4px; font-weight: 500;">Entity</label>
                    <select name="entity_id" id="entity_id" style="width: 100%; padding: 8px 12px; box-sizing: border-box; margin: 0;" @if(!empty($currentEntityId)) disabled @endif>
                        <option value="">All entities</option>
                        @foreach($entities ?? [] as $e)
                            <option value="{{ $e->id }}" {{ (int) ($entityId ?? request('entity_id')) === (int) $e->id ? 'selected' : '' }}>{{ $e->name }}</option>
                        @endforeach
                    </select>
                    @if(!empty($currentEntityId))
                        <input type="hidden" name="entity_id" value="{{ $currentEntityId }}">
                    @endif
                </div>
                <div style="flex: 1 1 180px; min-width: 160px;">
                    <label for="project_id" style="display: block; margin-bottom: 4px; font-weight: 500;">Project</label>
                    <select name="project_id" id="project_id" style="width: 100%; padding: 8px 12px; box-sizing: border-box; margin: 0;">
                        <option value="">All projects</option>
                        @foreach($projects ?? [] as $p)
                            <option
                                value="{{ $p->id }}"
                                data-entity="{{ $p->entity_id }}"
                                {{ (int) request('project_id') === $p->id ? 'selected' : '' }}
                            >
                                {{ $p->project_number }} — {{ $p->project_name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div style="flex: 1 1 150px; min-width: 140px;">
                    <label for="discipline" style="display: block; margin-bottom: 4px; font-weight: 500;">Discipline</label>
                    <select name="discipline" id="discipline" style="width: 100%; padding: 8px 12px; box-sizing: border-box; margin: 0;">
                        <option value="">All disciplines</option>
                        @foreach($disciplines ?? [] as $d)
                            <option value="{{ $d }}" {{ request('discipline') === $d ? 'selected' : '' }}>{{ $d }}</option>
                        @endforeach
                    </select>
                </div>
                <div style="flex: 1 1 150px; min-width: 140px;">
                    <label for="document_type" style="display: block; margin-bottom: 4px; font-weight: 500;">Doc type</label>
                    <select name="document_type" id="document_type" style="width: 100%; padding: 8px 12px; box-sizing: border-box; margin: 0;">
                        <option value="">All types</option>
                        @foreach($documentTypes ?? [] as $t)
                            <option value="{{ $t }}" {{ request('document_type') === $t ? 'selected' : '' }}>{{ $t }}</option>
                        @endforeach
                    </select>
                </div>
                <div style="flex: 1 1 150px; min-width: 140px;">
                    <label for="needs_review" style="display: block; margin-bottom: 4px; font-weight: 500;">Review</label>
                    <label style="display:flex; align-items:center; gap:8px; padding: 8px 0; margin:0; font-weight:400;">
                        <input type="checkbox" name="needs_review" id="needs_review" value="1" {{ !empty($needsReviewOnly) ? 'checked' : '' }}>
                        Needs review only
                    </label>
                </div>
                <div class="dms-search-submit-wrap">
                    <label for="dms-search-submit" style="display:block;visibility:hidden;margin:0;">Search</label>
                    <button type="submit" id="dms-search-submit">Search</button>
                </div>
            </div>
        </form>
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                var entitySelect = document.getElementById('entity_id');
                var projectSelect = document.getElementById('project_id');
                if (!entitySelect || !projectSelect) return;

                var allProjects = Array.from(projectSelect.querySelectorAll('option[data-entity]')).map(function (option) {
                    return {
                        value: option.value,
                        entityId: option.getAttribute('data-entity'),
                        label: option.textContent
                    };
                });

                function projectMatchesEntity(selectedEntityId, projectEntityAttr) {
                    if (!selectedEntityId) {
                        return true;
                    }
                    return String(selectedEntityId) === String(projectEntityAttr || '');
                }

                function filterProjectsByEntity() {
                    var entityId = entitySelect.value;
                    var previousProjectId = projectSelect.value;

                    projectSelect.innerHTML = '';
                    var allOpt = document.createElement('option');
                    allOpt.value = '';
                    allOpt.textContent = 'All projects';
                    projectSelect.appendChild(allOpt);

                    allProjects.forEach(function (project) {
                        if (!projectMatchesEntity(entityId, project.entityId)) {
                            return;
                        }
                        var option = document.createElement('option');
                        option.value = project.value;
                        option.textContent = project.label;
                        if (previousProjectId && project.value === previousProjectId) {
                            option.selected = true;
                        }
                        projectSelect.appendChild(option);
                    });

                    if (previousProjectId && projectSelect.value !== previousProjectId) {
                        projectSelect.value = '';
                    }
                }

                entitySelect.addEventListener('change', filterProjectsByEntity);
                filterProjectsByEntity();
            });
        </script>
    @endif
@endif
</div>{{-- /.dms-search-chrome --}}

@if(isset($documents) && $documents !== null)
<div class="dms-search-body">
    <div class="dms-search-count">
        Showing {{ $documents->count() }} document{{ $documents->count() === 1 ? '' : 's' }}
        @if(!empty($documentsLimited))
            <span>(first 1000 — refine filters to narrow further)</span>
        @endif
    </div>
    @if(!empty($fromSidebar) && request('project_id') && (request('document_type') || request('main_folder')))
        @php
            $folderTree = \App\Services\DocumentFilenameParser::sidebarFolderTree();
            $activeType = request('document_type');
            $mainFolder = request('main_folder');
            if (!$mainFolder && $activeType) {
                foreach ($folderTree as $folderName => $types) {
                    if (in_array($activeType, $types, true)) {
                        $mainFolder = $folderName;
                        break;
                    }
                }
            }
            $selectedProject = $projects->firstWhere('id', (int) request('project_id'));
            $scopeLabel = $activeType
                ? 'Document Type: '.$activeType
                : ('Category: '.$mainFolder.' (all subfolders)');
        @endphp

        <div class="dms-search-results-panel">
            <form method="GET" action="{{ route('documents.search') }}" class="card" style="margin-top: 0; margin-bottom: 0; max-width: none;">
                <input type="hidden" name="from_sidebar" value="1">
                <input type="hidden" name="main_folder" value="{{ $mainFolder }}">
                @if($activeType)
                    <input type="hidden" name="document_type" value="{{ $activeType }}">
                @endif
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; align-items: end;">
                    <div>
                        <label for="entity_id_switch" style="display: block; margin-bottom: 4px; font-weight: 500;">Entity</label>
                        <select name="entity_id" id="entity_id_switch" required style="width: 100%; padding: 8px 12px;" @if(!empty($currentEntityId)) disabled @endif>
                            <option value="">Select entity</option>
                            @foreach($entities ?? [] as $e)
                                <option value="{{ $e->id }}" {{ (int) ($entityId ?? request('entity_id')) === (int) $e->id ? 'selected' : '' }}>{{ $e->name }}</option>
                            @endforeach
                        </select>
                        @if(!empty($currentEntityId))
                            <input type="hidden" name="entity_id" value="{{ $currentEntityId }}">
                        @endif
                    </div>
                    <div>
                        <label for="project_id_switch" style="display: block; margin-bottom: 4px; font-weight: 500;">Project</label>
                        <select name="project_id" id="project_id_switch" required style="width: 100%; padding: 8px 12px;">
                            <option value="">Select project</option>
                            @foreach($projects ?? [] as $p)
                                <option
                                    value="{{ $p->id }}"
                                    data-entity="{{ $p->entity_id }}"
                                    {{ (int) request('project_id') === $p->id ? 'selected' : '' }}
                                >
                                    {{ $p->project_number }} — {{ $p->project_name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <button type="submit">Search</button>
                    </div>
                </div>
                <p style="margin: 10px 0 0; color: #64748b; font-size: 0.86rem;">
                    <strong>{{ $scopeLabel }}</strong>
                </p>
            </form>

            <section>
                @include('documents.partials.bulk-toolbar')
                <div class="card dms-grid-wrap dms-search-results" style="margin-top: 0;">
                    <table class="dms-grid-table dms-search-grid min-w-xl">
                        <thead>
                            <tr>
                                <th class="bulk-col"><input type="checkbox" class="bulk-select-all" aria-label="Select all documents"></th>
                                @include('documents.partials.column-filter-th', ['label' => 'Name', 'filterKey' => 'filter_name', 'sortKey' => 'name', 'colClass' => 'col-name'])
                                @include('documents.partials.column-filter-th', ['label' => 'Reference No', 'filterKey' => 'filter_reference', 'sortKey' => 'reference', 'colClass' => 'col-reference'])
                                @include('documents.partials.column-filter-th', ['label' => 'Revision No', 'filterKey' => 'filter_revision', 'sortKey' => 'revision', 'colClass' => 'col-revision'])
                                @include('documents.partials.column-filter-th', ['label' => 'Subject', 'filterKey' => 'filter_subject', 'sortKey' => 'subject', 'colClass' => 'col-subject'])
                                <th class="col-folder">Project Discipline</th>
                                @include('documents.partials.column-filter-th', ['label' => 'Project Number', 'filterKey' => 'filter_project', 'sortKey' => 'project', 'colClass' => 'col-project'])
                                <th class="col-project">Project Name</th>
                                <th class="col-project">Project Client</th>
                                <th class="col-project">Project Consultant</th>
                                @include('documents.partials.column-filter-th', ['label' => 'Modified', 'sortKey' => 'modified', 'colClass' => 'col-modified'])
                                @include('documents.partials.column-filter-th', ['label' => 'Modified By', 'sortKey' => 'modified_by', 'colClass' => 'col-modified-by'])
                                <th class="text-center" style="width: 48px;"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($documents as $doc)
                                @php
                                    $meta = \App\Services\DocumentMetaService::displayFor($doc);
                                    $referenceNo = $meta['reference_no'] ?? '—';
                                    $revisionNo = $meta['revision_no'] ?? '—';
                                    $subject = $meta['subject'] ?? '—';
                                @endphp
                                <tr>
                                    <td class="bulk-col"><input type="checkbox" class="bulk-select" value="{{ $doc->id }}" aria-label="Select {{ $doc->file_name }}"></td>
                                    <td class="col-name">
                                        @php $ext = strtolower(pathinfo((string) $doc->file_name, PATHINFO_EXTENSION) ?: 'pdf'); @endphp
                                        <div class="dms-file-cell">
                                            <span class="dms-file-icon dms-file-icon-{{ $ext === 'pdf' ? 'pdf' : 'file' }}" aria-hidden="true">{{ strtoupper($ext === 'pdf' ? 'PDF' : substr($ext, 0, 3)) }}</span>
                                            <span>
                                                @if(!empty($doc->file_available))
                                                    <a href="{{ route('documents.view', ['id' => $doc->id]) }}" target="_blank" rel="noopener">{{ $doc->file_name }}</a>
                                                @else
                                                    <span>{{ $doc->file_name }}</span>
                                                    <div class="dms-file-missing">File missing — re-upload this PDF to restore open/download</div>
                                                @endif
                                                @if(!empty($doc->needs_review))
                                                    <div class="dms-needs-review-badge" style="margin-top:4px; display:inline-block; padding:1px 6px; border-radius:2px; background:#fff3cd; color:#856404; font-size:0.72rem; font-weight:600;">Needs review</div>
                                                @endif
                                            </span>
                                        </div>
                                    </td>
                                    <td class="doc-ref-cell col-reference" data-doc-id="{{ $doc->id }}">{{ $referenceNo }}</td>
                                    <td class="doc-rev-cell col-revision" data-doc-id="{{ $doc->id }}">{{ $revisionNo }}</td>
                                    <td
                                        class="doc-subject-cell col-subject"
                                        data-doc-id="{{ $doc->id }}"
                                        data-file-name="{{ $doc->file_name }}"
                                        @if(
                                            !empty($doc->file_available)
                                            && ! $doc->metaIsManuallyReviewed()
                                            && (
                                                $subject === '—'
                                                || \App\Services\DocumentFilenameParser::isUnusableSubject($subject)
                                                || \App\Services\DocumentFilenameParser::looksLikeContractTitleSubject($subject)
                                            )
                                            && \App\Services\DocumentFilenameParser::shouldAttemptBrowserSubjectOcr($doc->ocr_text, $subject, (string) $doc->file_name, $referenceNo)
                                        )
                                            data-needs-ocr="1"
                                            data-view-url="{{ route('documents.view', ['id' => $doc->id, 'proxy' => 1]) }}"
                                            data-ocr-url="{{ route('documents.ocr-text', ['id' => $doc->id]) }}"
                                        @endif
                                    >{{ $subject }}</td>
                                    <td class="col-folder">{{ $doc->discipline ?: '—' }}</td>
                                    <td class="col-project">{{ $doc->project?->project_number ?? '—' }}</td>
                                    <td class="col-project">{{ $doc->project?->project_name ?? '—' }}</td>
                                    <td class="col-project">{{ $doc->project?->client_name ?? '—' }}</td>
                                    <td class="col-project">{{ $doc->project?->consultant ?? '—' }}</td>
                                    <td class="col-modified">{{ format_model_datetime($doc, 'updated_at') }}</td>
                                    <td class="col-modified-by">{{ $doc->modifiedBy?->name ?? ($doc->modifiedBy?->username ?? '—') }}</td>
                                    <td class="text-center">
                                        <div class="doc-actions-menu">
                                            <button
                                                type="button"
                                                class="doc-actions-trigger"
                                                onclick="toggleDocActionsMenu(event, '{{ $doc->id }}')"
                                                aria-label="Document actions"
                                            >&#8942;</button>
                                            <div id="doc-actions-dropdown-{{ $doc->id }}" class="doc-actions-dropdown" style="display: none;" onclick="event.stopPropagation();">
                                                <button type="button" class="doc-older-versions-btn" data-versions-id="{{ $doc->id }}" data-versions-file="{{ $doc->file_name }}">Older versions{{ !empty($doc->older_versions_count) ? ' ('.$doc->older_versions_count.')' : '' }}</button>
                                                <button
                                                    type="button"
                                                    class="doc-edit-meta-btn"
                                                    data-meta-id="{{ $doc->id }}"
                                                    data-meta-file="{{ $doc->file_name }}"
                                                    data-meta-ref="{{ $referenceNo }}"
                                                    data-meta-rev="{{ $revisionNo }}"
                                                    data-meta-subject="{{ $subject }}"
                                                    data-meta-folder="{{ $doc->document_type }}"
                                                    data-meta-locked="{{ $doc->folder_locked ? '1' : '0' }}"
                                                >Edit properties</button>
                                                @if(!empty($doc->file_available))
                                                    <a href="{{ route('documents.download', ['id' => $doc->id]) }}">Download</a>
                                                    <a href="{{ route('documents.view', ['id' => $doc->id]) }}" target="_blank" rel="noopener">Open</a>
                                                    <button type="button" onclick="closeDocActionsMenu('{{ $doc->id }}'); toggleInlinePreview('{{ $doc->id }}')">View</button>
                                                    <a href="{{ route('documents.edit', ['id' => $doc->id, 'return_url' => request()->fullUrl()]) }}">Edit</a>
                                                    <button type="button" onclick="closeDocActionsMenu('{{ $doc->id }}'); openBulkTargetModal('move', ['{{ $doc->id }}'])">Move</button>
                                                    <button type="button" onclick="closeDocActionsMenu('{{ $doc->id }}'); openBulkTargetModal('copy', ['{{ $doc->id }}'])">Copy</button>
                                                    <button type="button" class="doc-share-btn" data-share-id="{{ $doc->id }}" data-share-file="{{ $doc->file_name }}" data-share-project="{{ $doc->project?->project_number ?? '' }}">Share</button>
                                                    <form action="{{ route('documents.destroy', ['id' => $doc->id]) }}" method="POST" onsubmit="return confirm('Move this file to Trash? You can restore it later.');">
                                                        @csrf
                                                        @method('DELETE')
                                                        <button type="submit" class="doc-actions-delete-btn">Delete</button>
                                                    </form>
                                                @else
                                                    <form action="{{ route('documents.destroy', ['id' => $doc->id]) }}" method="POST" onsubmit="return confirm('Delete this record? File is already missing from storage.');">
                                                        @csrf
                                                        @method('DELETE')
                                                        <button type="submit" class="doc-actions-delete-btn">Delete</button>
                                                    </form>
                                                @endif
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                                @if(!empty($doc->file_available))
                                    <tr id="preview-row-{{ $doc->id }}" style="display:none; border-bottom: 1px solid #e2e8f0;">
                                        <td colspan="12" style="padding: 10px;">
                                            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                                                <strong>Inline Preview</strong>
                                                <button type="button" style="padding:4px 10px;" onclick="closeInlinePreview('{{ $doc->id }}')">Close preview</button>
                                            </div>
                                            <p id="preview-loading-{{ $doc->id }}" class="preview-loading" style="display:none;">Loading preview…</p>
                                            <iframe
                                                id="preview-frame-{{ $doc->id }}"
                                                class="preview-frame"
                                                src="about:blank"
                                                title="Preview {{ $doc->file_name }}"
                                                style="display:none;"
                                            ></iframe>
                                        </td>
                                    </tr>
                                @endif
                            @empty
                                <tr>
                                    <td colspan="12" style="padding: 14px;">No files found in this folder for selected project.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                var entitySelect = document.getElementById('entity_id_switch');
                var projectSelect = document.getElementById('project_id_switch');
                if (!entitySelect || !projectSelect) return;

                var selectedProjectId = projectSelect.value;
                var allProjects = Array.from(projectSelect.querySelectorAll('option[data-entity]')).map(function (option) {
                    return {
                        value: option.value,
                        entityId: option.getAttribute('data-entity'),
                        label: option.textContent
                    };
                });

                function projectMatchesEntity(selectedEntityId, projectEntityAttr) {
                    if (!selectedEntityId) {
                        return true;
                    }
                    return String(selectedEntityId) === String(projectEntityAttr || '');
                }

                function filterProjects() {
                    var entityId = entitySelect.value;
                    projectSelect.innerHTML = '<option value="">Select project</option>';
                    allProjects.forEach(function (project) {
                        if (!projectMatchesEntity(entityId, project.entityId)) return;
                        var option = document.createElement('option');
                        option.value = project.value;
                        option.textContent = project.label;
                        if (project.value === selectedProjectId) {
                            option.selected = true;
                        }
                        projectSelect.appendChild(option);
                    });
                }

                entitySelect.addEventListener('change', function () {
                    selectedProjectId = '';
                    filterProjects();
                });

                filterProjects();
            });
        </script>
    @else
        <div class="dms-search-results-panel">
        @include('documents.partials.bulk-toolbar')
        <div class="card dms-grid-wrap dms-search-results" style="margin-top: 0;">
            <table class="dms-grid-table dms-search-grid min-w-xl">
                <thead>
                    <tr>
                        <th class="bulk-col"><input type="checkbox" class="bulk-select-all" aria-label="Select all documents"></th>
                        @include('documents.partials.column-filter-th', ['label' => 'Name', 'filterKey' => 'filter_name', 'sortKey' => 'name', 'colClass' => 'col-name'])
                        @include('documents.partials.column-filter-th', ['label' => 'Reference No', 'filterKey' => 'filter_reference', 'sortKey' => 'reference', 'colClass' => 'col-reference'])
                        @include('documents.partials.column-filter-th', ['label' => 'Revision No', 'filterKey' => 'filter_revision', 'sortKey' => 'revision', 'colClass' => 'col-revision'])
                        @include('documents.partials.column-filter-th', ['label' => 'Subject', 'filterKey' => 'filter_subject', 'sortKey' => 'subject', 'colClass' => 'col-subject'])
                        @include('documents.partials.column-filter-th', ['label' => 'Folder', 'filterKey' => 'filter_folder', 'sortKey' => 'folder', 'colClass' => 'col-folder'])
                        @include('documents.partials.column-filter-th', ['label' => 'Project', 'filterKey' => 'filter_project', 'sortKey' => 'project', 'colClass' => 'col-project'])
                        @include('documents.partials.column-filter-th', ['label' => 'Modified', 'sortKey' => 'modified', 'colClass' => 'col-modified'])
                        @include('documents.partials.column-filter-th', ['label' => 'Modified By', 'sortKey' => 'modified_by', 'colClass' => 'col-modified-by'])
                        <th style="text-align: center; width: 48px;"></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($documents as $doc)
                        @php
                            $meta = \App\Services\DocumentMetaService::displayFor($doc);
                            $referenceNo = $meta['reference_no'] ?? '—';
                            $revisionNo = $meta['revision_no'] ?? '—';
                            $subject = $meta['subject'] ?? '—';
                        @endphp
                        <tr>
                            <td class="bulk-col"><input type="checkbox" class="bulk-select" value="{{ $doc->id }}" aria-label="Select {{ $doc->file_name }}"></td>
                            <td class="col-name">
                                @php $ext = strtolower(pathinfo((string) $doc->file_name, PATHINFO_EXTENSION) ?: 'pdf'); @endphp
                                <div class="dms-file-cell">
                                    <span class="dms-file-icon dms-file-icon-{{ $ext === 'pdf' ? 'pdf' : 'file' }}" aria-hidden="true">{{ strtoupper($ext === 'pdf' ? 'PDF' : substr($ext, 0, 3)) }}</span>
                                    <span>
                                        @if(!empty($doc->file_available))
                                            <a href="{{ route('documents.view', ['id' => $doc->id]) }}" target="_blank" rel="noopener">{{ $doc->file_name }}</a>
                                        @else
                                            <span>{{ $doc->file_name }}</span>
                                            <div class="dms-file-missing">File missing — re-upload this PDF to restore open/download</div>
                                        @endif
                                        @if(!empty($doc->needs_review))
                                            <div class="dms-needs-review-badge" style="margin-top:4px; display:inline-block; padding:1px 6px; border-radius:2px; background:#fff3cd; color:#856404; font-size:0.72rem; font-weight:600;">Needs review</div>
                                        @endif
                                    </span>
                                </div>
                            </td>
                            <td class="doc-ref-cell col-reference" data-doc-id="{{ $doc->id }}">{{ $referenceNo }}</td>
                            <td class="doc-rev-cell col-revision" data-doc-id="{{ $doc->id }}">{{ $revisionNo }}</td>
                            <td
                                class="doc-subject-cell col-subject"
                                data-doc-id="{{ $doc->id }}"
                                data-file-name="{{ $doc->file_name }}"
                                @if(
                                    !empty($doc->file_available)
                                    && ! $doc->metaIsManuallyReviewed()
                                    && (
                                        $subject === '—'
                                        || \App\Services\DocumentFilenameParser::isUnusableSubject($subject)
                                        || \App\Services\DocumentFilenameParser::looksLikeContractTitleSubject($subject)
                                    )
                                    && \App\Services\DocumentFilenameParser::shouldAttemptBrowserSubjectOcr($doc->ocr_text, $subject, (string) $doc->file_name, $referenceNo)
                                )
                                    data-needs-ocr="1"
                                    data-view-url="{{ route('documents.view', ['id' => $doc->id, 'proxy' => 1]) }}"
                                    data-ocr-url="{{ route('documents.ocr-text', ['id' => $doc->id]) }}"
                                @endif
                            >{{ $subject }}</td>
                            <td class="doc-folder-cell col-folder" data-doc-id="{{ $doc->id }}">{{ $doc->display_folder }}</td>
                            <td class="col-project">{{ $doc->project?->project_number ?? '—' }}@if($doc->project) — {{ $doc->project->project_name }}@endif</td>
                            <td class="col-modified">{{ format_model_datetime($doc, 'updated_at') }}</td>
                            <td class="col-modified-by">{{ $doc->modifiedBy?->name ?? ($doc->modifiedBy?->username ?? '—') }}</td>
                            <td style="text-align: center;">
                                <div class="doc-actions-menu">
                                    <button
                                        type="button"
                                        class="doc-actions-trigger"
                                        onclick="toggleDocActionsMenu(event, '{{ $doc->id }}')"
                                        aria-label="Document actions"
                                    >&#8942;</button>
                                    <div id="doc-actions-dropdown-{{ $doc->id }}" class="doc-actions-dropdown" style="display: none;" onclick="event.stopPropagation();">
                                        <button type="button" class="doc-older-versions-btn" data-versions-id="{{ $doc->id }}" data-versions-file="{{ $doc->file_name }}">Older versions{{ !empty($doc->older_versions_count) ? ' ('.$doc->older_versions_count.')' : '' }}</button>
                                        <button
                                            type="button"
                                            class="doc-edit-meta-btn"
                                            data-meta-id="{{ $doc->id }}"
                                            data-meta-file="{{ $doc->file_name }}"
                                            data-meta-ref="{{ $referenceNo }}"
                                            data-meta-rev="{{ $revisionNo }}"
                                            data-meta-subject="{{ $subject }}"
                                            data-meta-folder="{{ $doc->document_type }}"
                                            data-meta-locked="{{ $doc->folder_locked ? '1' : '0' }}"
                                        >Edit properties</button>
                                        @if(!empty($doc->file_available))
                                            <a href="{{ route('documents.download', ['id' => $doc->id]) }}">Download</a>
                                            <a href="{{ route('documents.view', ['id' => $doc->id]) }}" target="_blank" rel="noopener">Open</a>
                                            <button type="button" onclick="closeDocActionsMenu('{{ $doc->id }}'); toggleInlinePreview('{{ $doc->id }}')">View</button>
                                            <a href="{{ route('documents.edit', ['id' => $doc->id, 'return_url' => request()->fullUrl()]) }}">Edit</a>
                                            <button type="button" onclick="closeDocActionsMenu('{{ $doc->id }}'); openBulkTargetModal('move', ['{{ $doc->id }}'])">Move</button>
                                            <button type="button" onclick="closeDocActionsMenu('{{ $doc->id }}'); openBulkTargetModal('copy', ['{{ $doc->id }}'])">Copy</button>
                                            <button type="button" class="doc-share-btn" data-share-id="{{ $doc->id }}" data-share-file="{{ $doc->file_name }}" data-share-project="{{ $doc->project?->project_number ?? '' }}">Share</button>
                                            <form action="{{ route('documents.destroy', ['id' => $doc->id]) }}" method="POST" onsubmit="return confirm('Move this file to Trash? You can restore it later.');">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="doc-actions-delete-btn">Delete</button>
                                            </form>
                                        @else
                                            <form action="{{ route('documents.destroy', ['id' => $doc->id]) }}" method="POST" onsubmit="return confirm('Delete this record? File is already missing.');">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="doc-actions-delete-btn">Delete</button>
                                            </form>
                                        @endif
                                    </div>
                                </div>
                            </td>
                        </tr>
                        @if(!empty($doc->file_available))
                            <tr id="preview-row-{{ $doc->id }}" style="display:none;">
                                <td colspan="9">
                                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                                        <strong>Inline Preview</strong>
                                        <button type="button" style="padding:4px 10px;" onclick="closeInlinePreview('{{ $doc->id }}')">Close preview</button>
                                    </div>
                                    <p id="preview-loading-{{ $doc->id }}" class="preview-loading" style="display:none;">Loading preview…</p>
                                    <iframe
                                        id="preview-frame-{{ $doc->id }}"
                                        class="preview-frame"
                                        src="about:blank"
                                        title="Preview {{ $doc->file_name }}"
                                        style="display:none;"
                                    ></iframe>
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr>
                            <td colspan="9">No documents found.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        </div>{{-- /.dms-search-results-panel --}}
    @endif
    @include('documents.partials.bulk-actions')
</div>{{-- /.dms-search-body --}}
@endif
</div>{{-- /.dms-search-layout --}}

@php
    $shareErrorDocId = null;
    $shareErrorMessage = null;
    $shareContext = session('share_context', []);
    foreach ($errors->keys() as $errorKey) {
        if (str_starts_with($errorKey, 'share_email_')) {
            $shareErrorDocId = (int) str_replace('share_email_', '', $errorKey);
            $shareErrorMessage = $errors->first($errorKey);
            break;
        }
    }
@endphp

<div id="share-modal" class="share-modal" aria-hidden="true">
    <div class="share-modal-backdrop" onclick="closeShareModal()"></div>
    <div class="share-modal-card" role="dialog" aria-labelledby="share-modal-title" aria-modal="true">
        <h3 id="share-modal-title">Share document</h3>
        <p class="share-modal-file" id="share-modal-file-name"></p>

        <div id="share-modal-error" class="share-modal-error" style="display:none;"></div>

        <form id="share-modal-form" method="POST" action="">
            @csrf
            <div class="share-modal-field">
                <label for="share-modal-email">Recipient email address</label>
                <div class="share-email-wrap">
                    <input
                        type="text"
                        id="share-modal-email"
                        name="email"
                        placeholder="name@company.com (approved company domain)"
                        value="{{ old('email') }}"
                        required
                        autocomplete="off"
                        autocorrect="off"
                        autocapitalize="off"
                        spellcheck="false"
                        role="combobox"
                        aria-autocomplete="list"
                        aria-expanded="false"
                        aria-controls="share-email-suggestions"
                    >
                    <div id="share-email-suggestions" class="share-email-suggestions" role="listbox"></div>
                </div>
            </div>
            <div class="share-modal-field">
                <label for="share-modal-message">Message <span style="color:#94a3b8;">(optional)</span></label>
                <textarea
                    id="share-modal-message"
                    name="message"
                    placeholder="Add a short note for the recipient..."
                    maxlength="500"
                >{{ old('message') }}</textarea>
            </div>
            <p class="share-modal-from">
                Share to {{ \App\Services\CompanyEmailDomain::hint() }}.
                This email will be sent from <strong>{{ auth()->user()?->email }}</strong>
                with the document attached.
            </p>
            <div class="share-modal-actions">
                <button type="button" class="share-modal-cancel" onclick="closeShareModal()">Cancel</button>
                <button type="submit" class="share-modal-send" id="share-modal-send-btn">Send email</button>
            </div>
        </form>
    </div>
</div>

<div id="meta-edit-modal" class="share-modal" aria-hidden="true">
    <div class="share-modal-backdrop" onclick="closeMetaEditModal()"></div>
    <div class="share-modal-card" role="dialog" aria-labelledby="meta-edit-title" aria-modal="true">
        <h3 id="meta-edit-title">Edit document properties</h3>
        <p class="share-modal-file" id="meta-edit-file-name"></p>
        <div id="meta-edit-error" class="share-modal-error" style="display:none;"></div>
        <form id="meta-edit-form">
            <input type="hidden" id="meta-edit-id" value="">
            <div class="share-modal-field">
                <label for="meta-edit-ref">Reference No</label>
                <input type="text" id="meta-edit-ref" maxlength="255" autocomplete="off">
            </div>
            <div class="share-modal-field">
                <label for="meta-edit-rev">Revision No</label>
                <input type="text" id="meta-edit-rev" maxlength="16" autocomplete="off">
            </div>
            <div class="share-modal-field">
                <label for="meta-edit-subject">Subject</label>
                <textarea id="meta-edit-subject" maxlength="1000" rows="3"></textarea>
            </div>
            <div class="share-modal-field">
                <label for="meta-edit-folder">Folder</label>
                <select id="meta-edit-folder">
                    @foreach($allDocumentTypes ?? [] as $type)
                        <option value="{{ $type }}">{{ $type }}</option>
                    @endforeach
                </select>
                <p id="meta-edit-folder-locked" style="display:none; margin:6px 0 0; color:#856404; font-size:0.8rem;">Folder was locked on manual upload and cannot be changed here.</p>
            </div>
            <div class="share-modal-actions">
                <button type="button" class="share-modal-cancel" onclick="closeMetaEditModal()">Cancel</button>
                <button type="submit" id="meta-edit-save">Save</button>
            </div>
        </form>
    </div>
</div>

<div id="versions-modal" class="versions-modal share-modal" aria-hidden="true">
    <div class="share-modal-backdrop" onclick="closeVersionsModal()"></div>
    <div class="versions-modal-card" role="dialog" aria-labelledby="versions-modal-title" aria-modal="true">
        <h3 id="versions-modal-title">Document versions</h3>
        <p id="versions-modal-file" class="versions-modal-file"></p>
        <p class="versions-modal-help">Older versions are kept. Use <strong>Set as latest</strong> when you want search and downloads to use an older file again.</p>
        <div id="versions-modal-body" class="versions-modal-body">
            <p class="versions-modal-empty">Loading versions…</p>
        </div>
        <div class="versions-modal-actions">
            <button type="button" onclick="closeVersionsModal()">Close</button>
        </div>
    </div>
</div>

<script>
    function toggleDocActionsMenu(event, documentId) {
        event.stopPropagation();
        var dropdown = document.getElementById('doc-actions-dropdown-' + documentId);
        if (!dropdown) return;

        var opening = dropdown.style.display === 'none' || dropdown.style.display === '';
        document.querySelectorAll('.doc-actions-dropdown').forEach(function (menu) {
            menu.style.display = 'none';
        });
        dropdown.style.display = opening ? 'block' : 'none';
    }

    function closeDocActionsMenu(documentId) {
        var dropdown = document.getElementById('doc-actions-dropdown-' + documentId);
        if (dropdown) {
            dropdown.style.display = 'none';
        }
    }

    document.addEventListener('click', function () {
        document.querySelectorAll('.doc-actions-dropdown').forEach(function (menu) {
            menu.style.display = 'none';
        });
    });

    var previewCache = {};

    function previewUrlEndpoint(documentId) {
        return @json(url('/documents')) + '/' + documentId + '/preview-url';
    }

    function showPreviewLoading(documentId, message) {
        var loading = document.getElementById('preview-loading-' + documentId);
        if (!loading) return;
        loading.textContent = message || 'Loading preview…';
        loading.style.display = 'block';
    }

    function hidePreviewLoading(documentId) {
        var loading = document.getElementById('preview-loading-' + documentId);
        if (loading) {
            loading.style.display = 'none';
        }
    }

    function showPreviewFrame(documentId) {
        var frame = document.getElementById('preview-frame-' + documentId);
        if (frame) {
            frame.style.display = 'block';
        }
        hidePreviewLoading(documentId);
    }

    function toggleInlinePreview(documentId) {
        var previewRow = document.getElementById('preview-row-' + documentId);
        var frame = document.getElementById('preview-frame-' + documentId);
        if (!previewRow || !frame) return;

        var opening = previewRow.style.display === 'none' || previewRow.style.display === '';

        document.querySelectorAll('[id^="preview-row-"]').forEach(function (row) {
            if (row.id !== 'preview-row-' + documentId) {
                row.style.display = 'none';
            }
        });

        if (!opening) {
            previewRow.style.display = 'none';
            return;
        }

        previewRow.style.display = previewRow.tagName.toLowerCase() === 'tr' ? 'table-row' : 'block';

        if (previewCache[documentId]) {
            frame.src = previewCache[documentId];
            showPreviewFrame(documentId);
            return;
        }

        showPreviewLoading(documentId);
        frame.style.display = 'none';
        frame.src = 'about:blank';

        fetch(previewUrlEndpoint(documentId), {
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            },
            credentials: 'same-origin'
        })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('Preview unavailable');
                }
                return response.json();
            })
            .then(function (data) {
                if (!data.url) {
                    throw new Error('Preview unavailable');
                }

                previewCache[documentId] = data.url;

                var revealFrame = function () {
                    showPreviewFrame(documentId);
                };

                var revealTimer = window.setTimeout(revealFrame, 700);
                frame.onload = function () {
                    window.clearTimeout(revealTimer);
                    revealFrame();
                };
                frame.onerror = function () {
                    window.clearTimeout(revealTimer);
                    delete previewCache[documentId];
                    showPreviewLoading(documentId, 'Preview could not load. Try opening in a new tab.');
                    frame.style.display = 'none';
                };

                frame.src = data.url;
            })
            .catch(function () {
                showPreviewLoading(documentId, 'Preview could not load. Try opening in a new tab.');
                frame.style.display = 'none';
            });
    }

    function closeInlinePreview(documentId) {
        var previewRow = document.getElementById('preview-row-' + documentId);
        if (previewRow) {
            previewRow.style.display = 'none';
        }
    }

    function openShareModal(documentId, fileName, projectNumber) {
        var modal = document.getElementById('share-modal');
        var form = document.getElementById('share-modal-form');
        var fileEl = document.getElementById('share-modal-file-name');
        var errorEl = document.getElementById('share-modal-error');
        var emailInput = document.getElementById('share-modal-email');
        var sendBtn = document.getElementById('share-modal-send-btn');
        if (!modal || !form || !fileEl) return;

        form.action = @json(url('/documents')) + '/' + documentId + '/share';
        fileEl.textContent = fileName + (projectNumber ? ' · Project ' + projectNumber : '');
        if (errorEl) {
            errorEl.style.display = 'none';
            errorEl.textContent = '';
        }
        if (sendBtn) {
            sendBtn.disabled = false;
            sendBtn.textContent = 'Send email';
        }

        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';

        if (emailInput) {
            emailInput.value = emailInput.value || '';
            setTimeout(function () { emailInput.focus(); }, 50);
        }
        hideShareEmailSuggestions();
    }

    function closeShareModal() {
        var modal = document.getElementById('share-modal');
        if (!modal) return;
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
        hideShareEmailSuggestions();
    }

    var shareEmailSuggestTimer = null;
    var shareEmailActiveIndex = -1;
    var shareEmailSuggestionsData = [];
    var shareEmailSuggestionsUrl = @json(route('documents.share.email-suggestions'));

    function hideShareEmailSuggestions() {
        var list = document.getElementById('share-email-suggestions');
        var input = document.getElementById('share-modal-email');
        if (list) {
            list.classList.remove('is-open');
            list.innerHTML = '';
        }
        if (input) {
            input.setAttribute('aria-expanded', 'false');
        }
        shareEmailActiveIndex = -1;
        shareEmailSuggestionsData = [];
    }

    function shareEmailInitials(name, email) {
        var parts = String(name || '').trim().split(/\s+/).filter(Boolean);
        if (parts.length >= 2) {
            return (parts[0].charAt(0) + parts[parts.length - 1].charAt(0)).toUpperCase();
        }
        if (parts.length === 1 && parts[0].length >= 2) {
            return parts[0].slice(0, 2).toUpperCase();
        }
        var local = String(email || '').split('@')[0] || '';
        return (local.slice(0, 2) || '?').toUpperCase();
    }

    function shareEmailAvatarColor(email) {
        var palette = ['#0f6cbd', '#8764b8', '#13a10e', '#c239b3', '#ca5010', '#038387', '#4f6bed', '#6b4c9a'];
        var sum = 0;
        for (var i = 0; i < email.length; i++) {
            sum += email.charCodeAt(i);
        }
        return palette[sum % palette.length];
    }

    function renderShareEmailSuggestions(payload) {
        var list = document.getElementById('share-email-suggestions');
        var input = document.getElementById('share-modal-email');
        if (!list || !input) return;

        var items = Array.isArray(payload) ? payload : (payload.suggestions || []);
        var hint = payload && payload.hint ? payload.hint : null;

        shareEmailSuggestionsData = items;
        shareEmailActiveIndex = -1;
        list.innerHTML = '';

        if (!items.length) {
            var empty = document.createElement('div');
            empty.className = 'share-email-suggestions-empty';
            empty.textContent = hint || 'No company contacts found. Keep typing the email address.';
            list.appendChild(empty);
            list.classList.add('is-open');
            input.setAttribute('aria-expanded', 'true');
            return;
        }

        var recent = items.filter(function (item) { return item.group === 'recent'; });
        var other = items.filter(function (item) { return item.group !== 'recent'; });
        var flatIndex = 0;

        function appendSection(title, sectionItems) {
            if (!sectionItems.length) return;

            var heading = document.createElement('div');
            heading.className = 'share-email-suggestions-section';
            heading.textContent = title;
            list.appendChild(heading);

            sectionItems.forEach(function (item) {
                var currentIndex = flatIndex;
                flatIndex += 1;

                var button = document.createElement('button');
                button.type = 'button';
                button.className = 'share-email-suggestion';
                button.setAttribute('role', 'option');
                button.dataset.index = String(currentIndex);

                var avatar = document.createElement('span');
                avatar.className = 'share-email-suggestion-avatar';
                avatar.style.background = shareEmailAvatarColor(item.email);
                avatar.textContent = shareEmailInitials(item.name, item.email);

                var body = document.createElement('span');
                body.className = 'share-email-suggestion-body';

                var nameEl = document.createElement('span');
                nameEl.className = 'share-email-suggestion-name';
                nameEl.textContent = item.name || item.email;

                var emailEl = document.createElement('span');
                emailEl.className = 'share-email-suggestion-email';
                emailEl.textContent = item.email;

                body.appendChild(nameEl);
                body.appendChild(emailEl);
                button.appendChild(avatar);
                button.appendChild(body);

                button.addEventListener('mousedown', function (event) {
                    event.preventDefault();
                    selectShareEmailSuggestion(currentIndex);
                });

                list.appendChild(button);
            });
        }

        appendSection('Recent people', recent);
        appendSection('Other suggestions', other);

        list.classList.add('is-open');
        input.setAttribute('aria-expanded', 'true');
    }

    function selectShareEmailSuggestion(index) {
        var item = shareEmailSuggestionsData[index];
        var input = document.getElementById('share-modal-email');
        if (!item || !input) return;
        input.value = item.email;
        hideShareEmailSuggestions();
        input.focus();
    }

    function setShareEmailActiveSuggestion(index) {
        var list = document.getElementById('share-email-suggestions');
        if (!list) return;

        var buttons = list.querySelectorAll('.share-email-suggestion');
        buttons.forEach(function (button, i) {
            button.classList.toggle('is-active', i === index);
        });
        shareEmailActiveIndex = index;
    }

    function fetchShareEmailSuggestions(query) {
        return fetch(shareEmailSuggestionsUrl + '?q=' + encodeURIComponent(query), {
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            },
            credentials: 'same-origin'
        })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                return {
                    suggestions: Array.isArray(data.suggestions) ? data.suggestions : [],
                    hint: data.hint || null
                };
            })
            .catch(function () {
                return { suggestions: [], hint: null };
            });
    }

    function requestShareEmailSuggestions(query) {
        window.clearTimeout(shareEmailSuggestTimer);
        shareEmailSuggestTimer = window.setTimeout(function () {
            fetchShareEmailSuggestions(query).then(renderShareEmailSuggestions);
        }, 200);
    }

    function initShareEmailAutocomplete() {
        var input = document.getElementById('share-modal-email');
        if (!input || input.dataset.autocompleteReady === '1') return;
        input.dataset.autocompleteReady = '1';

        input.addEventListener('input', function () {
            var query = input.value.trim();

            if (query.length < 1) {
                hideShareEmailSuggestions();
                return;
            }

            requestShareEmailSuggestions(query);
        });

        input.addEventListener('focus', function () {
            var query = input.value.trim();
            if (query.length >= 1) {
                requestShareEmailSuggestions(query);
            }
        });

        input.addEventListener('keydown', function (event) {
            var list = document.getElementById('share-email-suggestions');
            if (!list || !list.classList.contains('is-open')) return;

            var count = shareEmailSuggestionsData.length;
            if (!count) return;

            if (event.key === 'ArrowDown') {
                event.preventDefault();
                var next = shareEmailActiveIndex + 1;
                if (next >= count) next = 0;
                setShareEmailActiveSuggestion(next);
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                var prev = shareEmailActiveIndex - 1;
                if (prev < 0) prev = count - 1;
                setShareEmailActiveSuggestion(prev);
            } else if (event.key === 'Enter' && shareEmailActiveIndex >= 0) {
                event.preventDefault();
                selectShareEmailSuggestion(shareEmailActiveIndex);
            } else if (event.key === 'Escape') {
                hideShareEmailSuggestions();
            }
        });

        input.addEventListener('blur', function () {
            window.setTimeout(hideShareEmailSuggestions, 150);
        });
    }

    document.addEventListener('DOMContentLoaded', initShareEmailAutocomplete);

    document.querySelectorAll('.doc-share-btn').forEach(function (shareBtn) {
        shareBtn.addEventListener('click', function (event) {
            event.preventDefault();
            event.stopPropagation();

            var docId = shareBtn.getAttribute('data-share-id');
            closeDocActionsMenu(docId);
            openShareModal(
                docId,
                shareBtn.getAttribute('data-share-file') || 'Document',
                shareBtn.getAttribute('data-share-project') || ''
            );
        });
    });

    document.getElementById('share-modal-form')?.addEventListener('submit', function () {
        var sendBtn = document.getElementById('share-modal-send-btn');
        if (sendBtn) {
            sendBtn.disabled = true;
            sendBtn.textContent = 'Sending...';
        }
    });

    var metaUpdateUrlTemplate = @json(url('/documents/__ID__/meta'));
    function metaUpdateUrl(documentId) {
        return metaUpdateUrlTemplate.replace('__ID__', String(documentId));
    }

    function openMetaEditModal(btn) {
        var modal = document.getElementById('meta-edit-modal');
        if (!modal) return;
        document.getElementById('meta-edit-id').value = btn.getAttribute('data-meta-id') || '';
        document.getElementById('meta-edit-file-name').textContent = btn.getAttribute('data-meta-file') || '';
        document.getElementById('meta-edit-ref').value = btn.getAttribute('data-meta-ref') || '';
        document.getElementById('meta-edit-rev').value = btn.getAttribute('data-meta-rev') || '';
        document.getElementById('meta-edit-subject').value = btn.getAttribute('data-meta-subject') || '';
        var folder = btn.getAttribute('data-meta-folder') || '';
        var folderSelect = document.getElementById('meta-edit-folder');
        if (folderSelect) {
            folderSelect.value = folder;
            var locked = btn.getAttribute('data-meta-locked') === '1';
            folderSelect.disabled = locked;
            var lockedNote = document.getElementById('meta-edit-folder-locked');
            if (lockedNote) lockedNote.style.display = locked ? 'block' : 'none';
        }
        var err = document.getElementById('meta-edit-error');
        if (err) {
            err.style.display = 'none';
            err.textContent = '';
        }
        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');
    }

    function closeMetaEditModal() {
        var modal = document.getElementById('meta-edit-modal');
        if (!modal) return;
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
    }

    document.querySelectorAll('.doc-edit-meta-btn').forEach(function (btn) {
        btn.addEventListener('click', function (event) {
            event.preventDefault();
            event.stopPropagation();
            var docId = btn.getAttribute('data-meta-id');
            closeDocActionsMenu(docId);
            openMetaEditModal(btn);
        });
    });

    document.getElementById('meta-edit-form')?.addEventListener('submit', function (event) {
        event.preventDefault();
        var id = document.getElementById('meta-edit-id').value;
        var saveBtn = document.getElementById('meta-edit-save');
        var err = document.getElementById('meta-edit-error');
        if (!id) return;
        if (saveBtn) {
            saveBtn.disabled = true;
            saveBtn.textContent = 'Saving...';
        }
        fetch(metaUpdateUrl(id), {
            method: 'PATCH',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || ''
            },
            credentials: 'same-origin',
            body: JSON.stringify({
                reference_no: document.getElementById('meta-edit-ref').value,
                revision_no: document.getElementById('meta-edit-rev').value,
                subject: document.getElementById('meta-edit-subject').value,
                document_type: document.getElementById('meta-edit-folder').disabled
                    ? undefined
                    : document.getElementById('meta-edit-folder').value
            })
        }).then(function (response) {
            return response.json().then(function (data) {
                return { ok: response.ok, data: data };
            });
        }).then(function (result) {
            if (!result.ok) {
                throw new Error((result.data && result.data.message) || 'Could not save properties.');
            }
            var data = result.data;
            document.querySelectorAll('.doc-ref-cell[data-doc-id="' + id + '"]').forEach(function (cell) {
                cell.textContent = data.reference_no || '—';
            });
            document.querySelectorAll('.doc-rev-cell[data-doc-id="' + id + '"]').forEach(function (cell) {
                cell.textContent = data.revision_no || '—';
            });
            document.querySelectorAll('.doc-subject-cell[data-doc-id="' + id + '"]').forEach(function (cell) {
                cell.textContent = data.subject || '—';
            });
            document.querySelectorAll('.doc-folder-cell[data-doc-id="' + id + '"]').forEach(function (cell) {
                cell.textContent = data.display_folder || data.document_type || '—';
            });
            document.querySelectorAll('.doc-edit-meta-btn[data-meta-id="' + id + '"]').forEach(function (btn) {
                btn.setAttribute('data-meta-ref', data.reference_no || '');
                btn.setAttribute('data-meta-rev', data.revision_no || '');
                btn.setAttribute('data-meta-subject', data.subject || '');
                btn.setAttribute('data-meta-folder', data.document_type || '');
                var badge = btn.closest('tr')?.querySelector('.dms-needs-review-badge');
                if (badge) badge.remove();
            });
            closeMetaEditModal();
        }).catch(function (error) {
            if (err) {
                err.style.display = 'block';
                err.textContent = error.message || 'Could not save properties.';
            }
        }).finally(function () {
            if (saveBtn) {
                saveBtn.disabled = false;
                saveBtn.textContent = 'Save';
            }
        });
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closeShareModal();
            closeVersionsModal();
            closeMetaEditModal();
        }
    });

    var documentVersionsUrlTemplate = @json(url('/documents/__ID__/versions'));
    var csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    function documentVersionsUrl(documentId) {
        return documentVersionsUrlTemplate.replace('__ID__', String(documentId));
    }

    function promoteVersion(version, button) {
        if (!version || !version.promote_url) {
            return;
        }

        var label = version.file_name || 'this version';
        if (!window.confirm('Set "' + label + '" as the latest version? Search and downloads will use this file.')) {
            return;
        }

        if (button) {
            button.disabled = true;
            button.textContent = 'Saving…';
        }

        fetch(version.promote_url, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
                'X-Requested-With': 'XMLHttpRequest'
            },
            credentials: 'same-origin',
            body: JSON.stringify({})
        })
            .then(function (response) {
                return response.json().then(function (data) {
                    if (!response.ok || !data.success) {
                        throw new Error(data.message || 'Could not set this version as latest.');
                    }
                    return data;
                });
            })
            .then(function () {
                window.location.reload();
            })
            .catch(function (error) {
                alert(error.message || 'Could not set this version as latest.');
                if (button) {
                    button.disabled = false;
                    button.textContent = 'Set as latest';
                }
            });
    }

    function closeVersionsModal() {
        var modal = document.getElementById('versions-modal');
        if (!modal) return;
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
    }

    function renderOlderVersionsTable(versions) {
        if (!versions.length) {
            return '<p class="versions-modal-empty">No older versions found for this file.</p>';
        }

        var rows = versions.map(function (version) {
            var actions = [];
            if (version.view_url) {
                actions.push('<a href="' + version.view_url + '" target="_blank" rel="noopener">View</a>');
            }
            if (version.download_url) {
                actions.push('<a href="' + version.download_url + '">Download</a>');
            }
            if (version.promote_url) {
                actions.push('<button type="button" class="doc-promote-version-btn" data-version-id="' + version.id + '" style="background:none;border:none;padding:0;color:inherit;cursor:pointer;text-decoration:underline;">Set as latest</button>');
            }
            if (!actions.length) {
                actions.push('<span style="color:#b91c1c;">File missing</span>');
            }

            return '<tr data-version-id="' + version.id + '">'
                + '<td style="word-break:break-word;">' + version.file_name + '</td>'
                + '<td style="white-space:nowrap;">' + (version.updated_at || '—') + '</td>'
                + '<td class="text-right" style="white-space:nowrap;">' + actions.join(' · ') + '</td>'
                + '</tr>';
        }).join('');

        return '<table class="dms-grid-table min-w-md">'
            + '<thead><tr><th>File</th><th>Modified</th><th class="text-right">Actions</th></tr></thead>'
            + '<tbody>' + rows + '</tbody>'
            + '</table>';
    }

    function openVersionsModal(documentId, fileName) {
        var modal = document.getElementById('versions-modal');
        var fileEl = document.getElementById('versions-modal-file');
        var bodyEl = document.getElementById('versions-modal-body');
        if (!modal || !fileEl || !bodyEl) return;

        fileEl.textContent = fileName || 'Document';
        bodyEl.innerHTML = '<p class="versions-modal-empty">Loading versions…</p>';
        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');

        fetch(documentVersionsUrl(documentId), {
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            },
            credentials: 'same-origin'
        })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('Could not load older versions.');
                }
                return response.json();
            })
            .then(function (data) {
                var versions = Array.isArray(data.older_versions) ? data.older_versions : [];
                bodyEl.innerHTML = renderOlderVersionsTable(versions);
                bodyEl.querySelectorAll('.doc-promote-version-btn').forEach(function (button) {
                    button.addEventListener('click', function () {
                        var versionId = button.getAttribute('data-version-id');
                        var version = versions.find(function (row) {
                            return String(row.id) === String(versionId);
                        });
                        promoteVersion(version, button);
                    });
                });
            })
            .catch(function () {
                bodyEl.innerHTML = '<p class="versions-modal-empty">Could not load older versions. Please try again.</p>';
            });
    }

    document.querySelectorAll('.doc-older-versions-btn').forEach(function (button) {
        button.addEventListener('click', function (event) {
            event.preventDefault();
            event.stopPropagation();

            var documentId = button.getAttribute('data-versions-id');
            closeDocActionsMenu(documentId);
            openVersionsModal(
                documentId,
                button.getAttribute('data-versions-file') || 'Document'
            );
        });
    });

    @if($shareErrorDocId)
        document.addEventListener('DOMContentLoaded', function () {
            openShareModal(
                '{{ $shareErrorDocId }}',
                @json($shareContext['file_name'] ?? 'Document'),
                @json($shareContext['project_number'] ?? '')
            );
            var errorEl = document.getElementById('share-modal-error');
            if (errorEl) {
                errorEl.style.display = 'block';
                errorEl.textContent = @json($shareErrorMessage);
            }
        });
    @endif
</script>

<script>
(function () {
    function closeAllColumnMenus(exceptId) {
        document.querySelectorAll('.dms-col-filter-menu.is-open').forEach(function (menu) {
            var id = menu.getAttribute('data-col-menu');
            if (exceptId && id === exceptId) return;
            menu.classList.remove('is-open');
            var btn = document.querySelector('[data-col-menu-toggle="' + id + '"]');
            if (btn) btn.setAttribute('aria-expanded', 'false');
        });
    }

    function navigateWithParams(mutator) {
        var url = new URL(window.location.href);
        mutator(url.searchParams);
        url.searchParams.delete('page');
        window.location.href = url.toString();
    }

    function setFilterParam(key, value) {
        navigateWithParams(function (params) {
            value = (value || '').trim();
            if (value === '') {
                params.delete(key);
            } else {
                params.set(key, value);
            }
        });
    }

    function setSort(sortKey, dir) {
        navigateWithParams(function (params) {
            params.set('sort', sortKey);
            params.set('dir', dir === 'desc' ? 'desc' : 'asc');
        });
    }

    function clearSort() {
        navigateWithParams(function (params) {
            params.delete('sort');
            params.delete('dir');
        });
    }

    var ALIGN_STORAGE_KEY = 'dms-search-col-align';
    var ALIGN_CLASSES = ['align-left', 'align-center', 'align-right'];

    function readAlignPrefs() {
        try {
            var raw = localStorage.getItem(ALIGN_STORAGE_KEY);
            var parsed = raw ? JSON.parse(raw) : {};
            return parsed && typeof parsed === 'object' ? parsed : {};
        } catch (e) {
            return {};
        }
    }

    function writeAlignPrefs(prefs) {
        try {
            localStorage.setItem(ALIGN_STORAGE_KEY, JSON.stringify(prefs));
        } catch (e) {}
    }

    function applyColumnAlign(colClass, align) {
        if (!colClass || ALIGN_CLASSES.indexOf('align-' + align) === -1) return;
        document.querySelectorAll('.dms-search-grid .' + colClass).forEach(function (el) {
            ALIGN_CLASSES.forEach(function (cls) { el.classList.remove(cls); });
            el.classList.add('align-' + align);
        });
    }

    function restoreColumnAlignments() {
        var prefs = readAlignPrefs();
        Object.keys(prefs).forEach(function (colClass) {
            applyColumnAlign(colClass, prefs[colClass]);
        });
    }

    function setColumnAlign(colClass, align) {
        var prefs = readAlignPrefs();
        if (align === 'left') {
            delete prefs[colClass];
        } else {
            prefs[colClass] = align;
        }
        writeAlignPrefs(prefs);
        applyColumnAlign(colClass, align);
    }

    document.addEventListener('DOMContentLoaded', function () {
        restoreColumnAlignments();

        document.querySelectorAll('[data-col-menu-toggle]').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var id = btn.getAttribute('data-col-menu-toggle');
                var menu = document.querySelector('[data-col-menu="' + id + '"]');
                if (!menu) return;
                var willOpen = !menu.classList.contains('is-open');
                closeAllColumnMenus(willOpen ? id : null);
                menu.classList.toggle('is-open', willOpen);
                btn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
                if (willOpen) {
                    var input = menu.querySelector('input');
                    if (input) {
                        setTimeout(function () { input.focus(); input.select(); }, 0);
                    }
                }
            });
        });

        document.querySelectorAll('[data-sort-set]').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                setSort(btn.getAttribute('data-sort-set'), btn.getAttribute('data-sort-dir') || 'asc');
            });
        });

        document.querySelectorAll('[data-sort-clear]').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                clearSort();
            });
        });

        document.querySelectorAll('[data-align-set]').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var colClass = btn.getAttribute('data-align-col');
                var align = btn.getAttribute('data-align-set') || 'left';
                setColumnAlign(colClass, align);
                closeAllColumnMenus();
            });
        });

        document.querySelectorAll('[data-filter-apply]').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var key = btn.getAttribute('data-filter-apply');
                var menu = btn.closest('.dms-col-filter-menu');
                var input = menu ? menu.querySelector('input[name="' + key + '"]') : null;
                setFilterParam(key, input ? input.value : '');
            });
        });

        document.querySelectorAll('[data-filter-clear]').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var key = btn.getAttribute('data-filter-clear');
                setFilterParam(key, '');
            });
        });

        document.querySelectorAll('.dms-col-filter-menu input').forEach(function (input) {
            input.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    setFilterParam(input.name, input.value);
                } else if (e.key === 'Escape') {
                    closeAllColumnMenus();
                }
            });
            input.addEventListener('click', function (e) {
                e.stopPropagation();
            });
        });

        document.addEventListener('click', function () {
            closeAllColumnMenus();
        });

        document.querySelectorAll('.dms-col-filter-menu').forEach(function (menu) {
            menu.addEventListener('click', function (e) {
                e.stopPropagation();
            });
        });
    });
})();
</script>

{{-- Browser OCR for scanned forms (Cloud has no Tesseract). Reads Title/Subject from page 1–2. --}}
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/tesseract.js@5.1.1/dist/tesseract.min.js"></script>
<script src="{{ asset('js/dms-pdf-ocr.js') }}?v=20261209c"></script>
<script>
(function () {
    var csrf = document.querySelector('meta[name="csrf-token"]');
    csrf = csrf ? csrf.getAttribute('content') : '';
    var formFieldsExtractUrl = @json(route('documents.extract-form-fields'));
    var visionAiEnabled = @json(app(\App\Services\FormFieldVisionExtractor::class)->enabled());
    if (!window.DmsPdfOcr) {
        return;
    }

    function cellsNeedingOcr() {
        return Array.prototype.slice.call(document.querySelectorAll('.doc-subject-cell[data-needs-ocr="1"]'));
    }

    function subjectLooksBlank(value) {
        var text = String(value || '').trim();
        return text === '' || text === '—' || text === 'Reading…';
    }

    function subjectLooksLikeContractTitle(value) {
        var text = String(value || '');
        return /SUPPLY\s*(?:&|AND)\s*INSTALLATION/i.test(text)
            && /(?:JOURI\s+HILLS|EDEN\s+HILLS|DUBAI\s+HILLS|WASL\s+GATE|PUBLIC\s+REALM)/i.test(text);
    }

    async function fillSubject(cell) {
        var viewUrl = cell.getAttribute('data-view-url');
        var ocrUrl = cell.getAttribute('data-ocr-url');
        var docId = cell.getAttribute('data-doc-id');
        if (!viewUrl || !ocrUrl) {
            return;
        }
        var triedKey = 'dms-ocr-tried:v10:' + docId;
        try {
            if (sessionStorage.getItem(triedKey) === '1') {
                cell.removeAttribute('data-needs-ocr');
                return;
            }
        } catch (e) {}
        cell.textContent = 'Reading…';
        cell.removeAttribute('data-needs-ocr');
        var finished = false;
        var watchdog = setTimeout(function () {
            if (!finished && cell.textContent === 'Reading…') {
                cell.textContent = '—';
            }
        }, 90000);
        try {
            var text = await window.DmsPdfOcr.extractPdfFormText(viewUrl, {
                maxPages: 2,
                timeoutMs: 80000,
                aiExtractUrl: visionAiEnabled ? formFieldsExtractUrl : '',
                csrf: csrf,
                documentId: docId
            });
            if (!text || text.length < 20) {
                cell.textContent = '—';
                return;
            }
            var response = await fetch(ocrUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({ ocr_text: text })
            });
            if (!response.ok) {
                throw new Error('save failed');
            }
            var data = await response.json();
            var nextSubject = data.subject || '—';
            if (subjectLooksLikeContractTitle(nextSubject)) {
                nextSubject = '—';
            }
            cell.textContent = nextSubject;
            // Only remember a successful read — blank/contract-title must retry on refresh.
            if (!subjectLooksBlank(nextSubject) && !subjectLooksLikeContractTitle(nextSubject)) {
                try {
                    sessionStorage.setItem(triedKey, '1');
                } catch (e) {}
            }
            var refCell = document.querySelector('.doc-ref-cell[data-doc-id="' + docId + '"]');
            if (refCell && data.reference_no) {
                refCell.textContent = data.reference_no;
            }
            var revCell = document.querySelector('.doc-rev-cell[data-doc-id="' + docId + '"]');
            if (revCell && data.revision_no) {
                revCell.textContent = data.revision_no;
            }
            var folderCell = document.querySelector('.doc-folder-cell[data-doc-id="' + docId + '"]');
            if (folderCell && data.folder) {
                folderCell.textContent = data.folder;
            }
        } catch (e) {
            cell.textContent = '—';
        } finally {
            finished = true;
            clearTimeout(watchdog);
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        var queue = cellsNeedingOcr();
        if (!queue.length) {
            return;
        }
        (async function run() {
            for (var i = 0; i < queue.length; i++) {
                await fillSubject(queue[i]);
            }
        })();
    });
})();
</script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('select[name="project_id"]').forEach(function (select) {
        if (select.dataset.pickerReady === '1') {
            return;
        }
        select.dataset.pickerReady = '1';

        var wrap = document.createElement('div');
        wrap.className = 'dms-project-picker';
        select.parentNode.insertBefore(wrap, select);
        wrap.appendChild(select);
        select.classList.add('dms-project-picker-native');
        select.setAttribute('tabindex', '-1');
        select.setAttribute('aria-hidden', 'true');

        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'dms-project-picker-btn';
        btn.setAttribute('aria-haspopup', 'listbox');
        btn.setAttribute('aria-expanded', 'false');
        wrap.appendChild(btn);

        var menu = document.createElement('div');
        menu.className = 'dms-project-picker-menu';
        menu.hidden = true;
        menu.setAttribute('role', 'listbox');
        wrap.appendChild(menu);

        function optionLabel(option) {
            return (option.textContent || '').replace(/\s+/g, ' ').trim();
        }

        function syncButton() {
            var option = select.options[select.selectedIndex];
            var label = option ? optionLabel(option) : '';
            btn.textContent = label || 'All projects';
            btn.title = label;
        }

        function rebuild() {
            menu.textContent = '';
            Array.prototype.forEach.call(select.options, function (option) {
                var item = document.createElement('div');
                item.className = 'dms-project-picker-option';
                item.setAttribute('role', 'option');
                var label = optionLabel(option);
                item.textContent = label;
                item.title = label;
                if (option.selected) {
                    item.classList.add('is-selected');
                    item.setAttribute('aria-selected', 'true');
                }
                item.addEventListener('click', function () {
                    select.value = option.value;
                    select.dispatchEvent(new Event('change', { bubbles: true }));
                    syncButton();
                    closeMenu();
                });
                menu.appendChild(item);
            });
            syncButton();
        }

        function placeMenu() {
            var main = document.querySelector('.main-content');
            var btnRect = btn.getBoundingClientRect();
            var limitRight = main ? main.getBoundingClientRect().right - 16 : window.innerWidth - 16;
            var available = Math.max(btn.offsetWidth, limitRight - btnRect.left);
            menu.style.width = Math.min(480, available) + 'px';
        }

        function openMenu() {
            rebuild();
            placeMenu();
            menu.hidden = false;
            btn.setAttribute('aria-expanded', 'true');
        }

        function closeMenu() {
            menu.hidden = true;
            btn.setAttribute('aria-expanded', 'false');
        }

        btn.addEventListener('click', function () {
            if (menu.hidden) {
                openMenu();
            } else {
                closeMenu();
            }
        });

        document.addEventListener('click', function (event) {
            if (!wrap.contains(event.target)) {
                closeMenu();
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                closeMenu();
            }
        });

        select.addEventListener('change', syncButton);

        var observer = new MutationObserver(function () {
            rebuild();
        });
        observer.observe(select, { childList: true });

        rebuild();
    });
});
</script>

@endsection
