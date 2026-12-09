<?php

namespace App\Models;

use App\Services\DocumentFilenameParser;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class Document extends Model
{
    use SoftDeletes;
    /**
     * Persist timestamps in UTC; display via LocalDateTime / app timezone.
     */
    protected function serializeDate(DateTimeInterface $date): string
    {
        return Carbon::instance($date)->timezone('UTC')->format('Y-m-d H:i:s');
    }

    /**
     * @param  mixed  $value
     */
    protected function asDateTime($value): Carbon
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->timezone(config('app.timezone', 'Asia/Dubai'));
        }

        if (is_string($value) && $value !== '') {
            return Carbon::parse($value, 'UTC')->timezone(config('app.timezone', 'Asia/Dubai'));
        }

        return parent::asDateTime($value);
    }

    protected $fillable = [
        'entity_id',
        'project_id',
        'discipline',
        'document_type',
        'folder_locked',
        'file_name',
        'reference_no',
        'revision_no',
        'subject',
        'meta_source',
        'meta_confidence',
        'needs_review',
        'meta_reviewed_at',
        'meta_reviewed_by',
        'file_path',
        'ocr_text',
        'modified_by_user_id',
    ];

    protected $casts = [
        'folder_locked' => 'boolean',
        'needs_review' => 'boolean',
        'meta_confidence' => 'float',
        'meta_reviewed_at' => 'datetime',
    ];

    public function entity()
    {
        return $this->belongsTo(Entity::class)->withTrashed();
    }

    public function project()
    {
        return $this->belongsTo(Project::class)->withTrashed();
    }

    public function modifiedBy()
    {
        return $this->belongsTo(User::class, 'modified_by_user_id');
    }

    public function metaReviewedBy()
    {
        return $this->belongsTo(User::class, 'meta_reviewed_by');
    }

    /**
     * Manual review locks auto-repair / OCR overwrite of reference and subject.
     */
    public function metaIsManuallyReviewed(): bool
    {
        return strcasecmp((string) ($this->meta_source ?? ''), 'manual') === 0
            || ($this->meta_reviewed_at !== null && ! (bool) $this->needs_review);
    }

    /**
     * AI-filled or manually reviewed meta must not be overwritten by OCR / list repair.
     * Incomplete AI rows (blank Subject) stay unlocked so Description can still be filled.
     */
    public function metaLocksAutoMeta(): bool
    {
        $source = strtolower(trim((string) ($this->meta_source ?? '')));

        if ($source === 'manual'
            || ($this->meta_reviewed_at !== null && ! (bool) $this->needs_review)) {
            return true;
        }

        if ($source === 'ai') {
            $subject = trim((string) ($this->subject ?? ''));
            $reference = trim((string) ($this->reference_no ?? ''));
            // Blank Reference must stay unlocked so filename Ref. No can fill.
            if ($reference === '' || $reference === '—') {
                return false;
            }
            if ($subject === '' || $subject === '—') {
                return false;
            }
            // Form-banner junk (e.g. "APPROVAL", "Employer Instruction (EI) Form") stays unlocked.
            if (\App\Services\DocumentFilenameParser::isUnusableSubject($subject)) {
                return false;
            }
            // Contract Title / project works line must not lock Material Submittal Subject.
            if (\App\Services\DocumentFilenameParser::looksLikeContractTitleSubject($subject)) {
                return false;
            }
            // Mail WTRAN/EMPI must never lock — replace with attachment Document No.
            if (preg_match('/-WTRAN-|-EMPI-/i', $reference)) {
                return false;
            }
            // Contract Ref mistaken for letter Ref stays unlocked.
            if (\App\Services\DocumentFilenameParser::looksLikeContractReference($reference)) {
                return false;
            }
            // Material Submittal Ref stored on an MIR/WIR filename stays unlocked.
            if (\App\Services\DocumentFilenameParser::looksLikeSecondarySubmittalReference($reference)
                && preg_match('/(?:^|[-_\/])(?:MIR|WIR|RFI|NCR)(?:[-_\/]|$)/i', (string) ($this->file_name ?? ''))) {
                return false;
            }
            // CVI filename filed as Engineers Instruction (or stamp Subject) stays unlocked.
            if (preg_match('/(?:^|[-_\/])CVI(?:[-_\/]|$)/i', (string) ($this->file_name ?? ''))
                && (strcasecmp((string) ($this->document_type ?? ''), 'Engineers Instruction') === 0
                    || \App\Services\DocumentFilenameParser::looksLikeStampAnnotationSubject($subject))) {
                return false;
            }
            if (\App\Services\DocumentFilenameParser::looksLikeStampAnnotationSubject($subject)) {
                return false;
            }
            // Shop drawing filename must unlock when AI stored a sibling Drawing No / wrong Rev.
            $fileName = (string) ($this->file_name ?? '');
            if (preg_match('/(?:^|[-_\/])(?:SD|SDR|SDS)(?:[-_\/]|$)/i', $fileName)) {
                $ocrText = (string) ($this->ocr_text ?? '');
                if ($ocrText !== '') {
                    $fromPage = \App\Services\DocumentFilenameParser::extractReferenceAndSubject($ocrText, $fileName);
                    $pageRef = trim((string) ($fromPage['reference_no'] ?? ''));
                    if ($pageRef !== '' && $pageRef !== '—'
                        && strcasecmp($pageRef, $reference) !== 0
                        && \App\Services\DocumentFilenameParser::referencesDifferOnlyByOcrConfusion($reference, $pageRef)) {
                        return false;
                    }
                }
                $fromName = \App\Services\DocumentFilenameParser::extractReferenceAndSubject(null, $fileName);
                $nameRef = trim((string) ($fromName['reference_no'] ?? ''));
                if ($nameRef !== '' && $nameRef !== '—'
                    && ! \App\Services\DocumentFilenameParser::referencesDifferOnlyByOcrConfusion($reference, $nameRef)
                    && ! \App\Services\DocumentFilenameParser::referencesAreSameDocument($reference, $nameRef)
                    && ! \App\Services\DocumentFilenameParser::referenceExtends($reference, $nameRef)
                    && ! \App\Services\DocumentFilenameParser::referenceExtends($nameRef, $reference)) {
                    return false;
                }
                $detectedRev = \App\Services\DocumentFilenameParser::revisionNumber(
                    (string) ($this->ocr_text ?? ''),
                    $fileName,
                    $reference
                );
                $storedRev = trim((string) ($this->revision_no ?? ''));
                if ($detectedRev !== null && $storedRev !== '' && $storedRev !== '—'
                    && strcasecmp($detectedRev, $storedRev) !== 0) {
                    return false;
                }
                // Filename …-03 must unlock a locked Rev 00.
                if (preg_match('/-(\d{2})\.pdf$/i', $fileName, $m)
                    && $storedRev !== '' && $storedRev !== '—'
                    && strcasecmp(str_pad((string) ((int) $m[1]), 2, '0', STR_PAD_LEFT), str_pad((string) ((int) $storedRev), 2, '0', STR_PAD_LEFT)) !== 0) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Single source of truth for the "Folder" label shown in lists.
     *
     * Delegates to DocumentFilenameParser::folderSubLabel so the dashboard,
     * search results and project dashboard all surface the same folder for
     * a given row.
     */
    public function getDisplayFolderAttribute(): string
    {
        try {
            return DocumentFilenameParser::folderSubLabel(
                $this->document_type,
                $this->file_name,
                $this->ocr_text,
                (bool) $this->folder_locked
            );
        } catch (\Throwable $e) {
            $type = trim((string) $this->document_type);

            return $type !== '' ? $type : '—';
        }
    }
}
