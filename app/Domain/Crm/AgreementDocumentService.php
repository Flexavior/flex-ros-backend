<?php

namespace App\Domain\Crm;

use App\Models\Agreement;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class AgreementDocumentService
{
    public function storeFile(Agreement $agreement, UploadedFile $file): Agreement
    {
        if ($agreement->storage_path) {
            Storage::disk('local')->delete($agreement->storage_path);
        }

        $ext = strtolower($file->getClientOriginalExtension() ?: 'bin');
        $basename = 'agreement-'.$agreement->id.'-'.Str::lower(Str::random(8)).'.'.$ext;
        $relative = 'customer-agreements/'.$agreement->customer_id.'/'.$basename;

        Storage::disk('local')->putFileAs(
            'customer-agreements/'.$agreement->customer_id,
            $file,
            $basename
        );

        $agreement->fill([
            'storage_path' => $relative,
            'original_filename' => $file->getClientOriginalName(),
        ]);
        $agreement->save();

        return $agreement->fresh();
    }

    public function deleteFile(Agreement $agreement): void
    {
        if ($agreement->storage_path) {
            Storage::disk('local')->delete($agreement->storage_path);
            $agreement->forceFill([
                'storage_path' => null,
                'original_filename' => null,
            ])->save();
        }
    }
}