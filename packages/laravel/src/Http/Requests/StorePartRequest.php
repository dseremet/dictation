<?php

namespace Ditactic\Dictation\Http\Requests;

use Ditactic\Dictation\Support\AudioMime;
use Illuminate\Foundation\Http\FormRequest;

class StorePartRequest extends FormRequest
{
    public const OFFSET_SLACK_MS = 5000;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $mimes = array_values(array_unique(array_filter(array_map(
            [AudioMime::class, 'normalize'],
            (array) config('dictation.limits.allowed_mimes', array_keys(AudioMime::EXTENSIONS)),
        ))));

        $maxTotal = (int) config('dictation.limits.max_duration_ms', 600000) + self::OFFSET_SLACK_MS;

        return [
            'audio' => [
                'required',
                'file',
                'mimetypes:'.implode(',', $mimes),
                'max:'.(int) config('dictation.parts.max_size_kb', 10240),
            ],
            'index' => ['required', 'integer', 'min:0', 'max:'.max(0, (int) config('dictation.parts.max_count', 200) - 1)],
            'duration_ms' => ['required', 'integer', 'min:1', 'max:'.(int) config('dictation.parts.max_duration_ms', 120000)],
            'offset_ms' => [
                'required',
                'integer',
                'min:0',
                function (string $attribute, mixed $value, \Closure $fail) use ($maxTotal) {
                    if ((int) $value + (int) $this->input('duration_ms') > $maxTotal) {
                        $fail('The part ends after the longest allowed recording.');
                    }
                },
            ],
        ];
    }

    public function attributes(): array
    {
        return ['audio' => 'audio file'];
    }
}
