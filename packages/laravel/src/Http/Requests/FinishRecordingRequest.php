<?php

namespace Ditactic\Dictation\Http\Requests;

class FinishRecordingRequest extends StoreRecordingRequest
{
    public function rules(): array
    {
        $rules = parent::rules();

        unset($rules['chunked'], $rules['language'], $rules['recordable_type'], $rules['recordable_id']);

        return $rules + [
            'parts' => ['required', 'integer', 'min:0', 'max:'.(int) config('dictation.parts.max_count', 200)],
            'fallback' => ['sometimes', 'boolean'],
        ];
    }
}
