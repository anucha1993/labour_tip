<?php

namespace App\Models\company;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/** Attachment of a ticket message, kept on the local (private) disk under employer-tickets/<ticket>/. */
class EmployerTicketFile extends Model
{
    public const MAX_FILES = 3;

    public const MAX_KB = 10240;

    public const MIMES = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'xlsx', 'xls', 'docx', 'doc'];

    protected $table = 'employer_ticket_files';

    public $timestamps = false;

    protected $fillable = ['ticket_id', 'message_id', 'disk', 'path', 'original_name', 'size', 'mime', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];

    public function message()
    {
        return $this->belongsTo(EmployerTicketMessage::class, 'message_id');
    }

    public function exists(): bool
    {
        try {
            return Storage::disk($this->disk ?: 'local')->exists($this->path);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->mime, 'image/');
    }

    public function extension(): string
    {
        return strtolower(pathinfo($this->original_name, PATHINFO_EXTENSION));
    }

    public function humanSize(): string
    {
        $b = (int) $this->size;
        if ($b >= 1048576) {
            return number_format($b / 1048576, 1) . ' MB';
        }

        return number_format(max(1, $b / 1024)) . ' KB';
    }

    /** Streams a local file; for R2 / S3 redirects to a presigned URL (15 min) so the host never serves the bytes. */
    public function response()
    {
        $safe = preg_replace('/[\\/:*?"<>|]+/u', '-', $this->original_name) ?: 'file';
        $disposition = $this->isImage() || $this->mime === 'application/pdf' ? 'inline' : 'attachment';
        $diskName = $this->disk ?: 'local';
        if (config("filesystems.disks.{$diskName}.driver") === 's3') {
            try {
                return redirect()->away(Storage::disk($diskName)->temporaryUrl($this->path, now()->addMinutes(15), [
                    'ResponseContentDisposition' => $disposition . '; filename="' . $safe . '"',
                ]));
            } catch (\RuntimeException $e) {
                // adapter without presigned URLs (e.g. a faked disk in tests): stream through instead
            }
        }

        return Storage::disk($diskName)->response($this->path, $safe, [], $disposition);
    }

    public function toPortal(?string $url = null): array
    {
        return ['id' => $this->id, 'name' => $this->original_name, 'size' => (int) $this->size, 'size_text' => $this->humanSize(), 'is_image' => $this->isImage(), 'ext' => $this->extension(), 'url' => $url];
    }
}
