<?php

declare(strict_types=1);

namespace App\Http\Requests\Kyc;

use App\Rules\DocumentUploadRule;
use App\Services\Kyc\Center\KycSlot;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/*
 * Validation of one KYC Center upload, shared by the member page (POST /kyc/{slot}/upload) and the JSON API
 * (POST /api/v1/kyc/center/{slot}/upload).
 *
 * The slot comes from the ROUTE, never from the body. The member is never a field: this class does not read, and
 * KycCenterService does not accept, a user id. Only validated() keys reach the service.
 *
 *   document_type  must be a type that belongs to the slot (a passport in the Proof of Address slot is a 422)
 *   document       required; DocumentUploadRule checks the REAL content type, the extension whitelist, size and image sanity;
 *                  the Selfie slot additionally takes photos only
 *   document_back  required for a card (National ID, Driver's License); optional and ignored otherwise
 *
 * The state-dependent rules (the slot is under review, uploads are switched off) are not validation: they are
 * KycCenterException, thrown by KycCenterService.
 */
final class SubmitKycDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function slot(): ?KycSlot
    {
        $slot = $this->route('slot');

        return is_string($slot) ? KycSlot::tryFrom($slot) : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $slot = $this->slot();
        $maxKb = (int) config('account_verification.uploads.max_file_kb', 10240);
        $types = $slot === null ? [] : array_map(static fn ($type): string => $type->value, $slot->documentTypes());
        $needsBack = $slot !== null && $slot->needsBack((string) $this->input('document_type'));

        $front = ['bail', 'required', 'file', 'max:'.$maxKb, new DocumentUploadRule];
        $back = ['bail', $needsBack ? 'required' : 'nullable', 'file', 'max:'.$maxKb, new DocumentUploadRule];

        if ($slot !== null && $slot->imagesOnly()) {
            // Content-based (the file is sniffed), not the extension the client chose.
            $front[] = 'mimetypes:image/jpeg,image/png,image/webp';
            $back[] = 'mimetypes:image/jpeg,image/png,image/webp';
        }

        return [
            'document_type' => ['bail', 'required', 'string', Rule::in($types)],
            'document' => $front,
            'document_back' => $back,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'document_type.in' => 'This document type cannot be uploaded here.',
            'document_type.required' => 'Please choose the type of document.',
            'document.required' => 'Please choose a file to upload.',
            'document.mimetypes' => 'Please upload a photo (JPG, PNG or WEBP).',
            'document_back.required' => 'Please upload the back of your card as well.',
            'document_back.mimetypes' => 'Please upload a photo (JPG, PNG or WEBP).',
        ];
    }
}
