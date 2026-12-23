<?php

namespace App\Concerns;

trait AttachmentValidationMessages
{
    /**
     * @return array<string, string>
     */
    protected function attachmentValidationMessages(): array
    {
        return [
            'attachments.required' => 'Lampiran wajib diunggah.',
            'attachments.array' => 'Lampiran harus berupa daftar file.',
            'attachments.min' => 'Minimal 1 lampiran wajib diunggah.',
            'attachments.max' => 'Maksimal 10 lampiran per pengajuan.',
            'attachments.*.required' => 'File lampiran wajib diunggah.',
            'attachments.*.file' => 'Lampiran harus berupa file yang valid.',
            'attachments.*.mimes' => 'Lampiran harus berupa file JPG, JPEG, PNG, atau PDF.',
            'attachments.*.max' => 'Ukuran tiap lampiran maksimal 2 MB.',
            'attachment.file' => 'Lampiran harus berupa file yang valid.',
            'attachment.mimes' => 'Lampiran harus berupa file JPG, JPEG, PNG, atau PDF.',
            'attachment.max' => 'Ukuran lampiran maksimal 2 MB.',
        ];
    }
}
