<?php

namespace App\Concerns;

use App\Models\Attachment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Hands out a file kept on a private disk. Whoever calls this must have
 * checked the viewer's access first.
 *
 * @property string $disk
 * @property string $path
 * @property string $name
 * @property string|null $mime_type
 */
trait ServesStoredFile
{
    /**
     * Whether the file can be shown inline as an image.
     */
    public function isPreviewable(): bool
    {
        return in_array($this->mime_type, Attachment::PREVIEWABLE_TYPES, true);
    }

    /**
     * Whether to hand the file out via a short-lived signed link straight
     * from the storage service, rather than streaming it through the app.
     */
    public function usesSignedUrls(): bool
    {
        return config("filesystems.disks.{$this->disk}.driver") === 's3';
    }

    /**
     * A signed link to the file, valid for a few minutes, that the storage
     * service serves with the right name and disposition.
     */
    public function signedUrl(bool $inline = false): string
    {
        $fallback = str_replace(['/', '\\', '%'], '-', Str::ascii($this->name));

        return Storage::disk($this->disk)->temporaryUrl($this->path, now()->addMinutes(5), [
            'ResponseContentType' => $inline ? $this->mime_type : 'application/octet-stream',
            'ResponseContentDisposition' => HeaderUtils::makeDisposition($inline ? 'inline' : 'attachment', $this->name, $fallback),
        ]);
    }

    /**
     * The file as a download under its original name.
     */
    public function downloadResponse(): StreamedResponse|RedirectResponse
    {
        if ($this->usesSignedUrls()) {
            return redirect()->away($this->signedUrl());
        }

        return Storage::disk($this->disk)->download($this->path, $this->name, [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * PDF.js reads these bytes from the authenticated origin, including for
     * private S3 disks. Keep the browser's attachment disposition.
     */
    public function pdfResponse(): StreamedResponse
    {
        abort_unless($this->mime_type === 'application/pdf', 404);

        return Storage::disk($this->disk)->download($this->path, $this->name, [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * The image shown inline. Other files are refused so nothing uploaded
     * can run in the browser as part of this site.
     */
    public function previewResponse(): StreamedResponse|RedirectResponse
    {
        abort_unless($this->isPreviewable(), 404);

        if ($this->usesSignedUrls()) {
            return redirect()->away($this->signedUrl(inline: true));
        }

        return Storage::disk($this->disk)->response($this->path, $this->name, [
            'Content-Type' => $this->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
