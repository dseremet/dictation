"""``POST /v1/text/normalize``: the same normaliser the transcription endpoint
applies to its output (numbers to digits, spoken punctuation commands,
glossary, units), for text that was cut up after transcription."""

from __future__ import annotations

from fastapi import APIRouter, Depends, Request

from asr_engine.api.errors import ApiError
from asr_engine.api.schemas import NormalizeRequest, NormalizeResponse
from asr_engine.auth import require_api_key
from asr_engine.config import SUPPORTED_LANGUAGES
from asr_engine.normalizer import normalize

router = APIRouter(dependencies=[Depends(require_api_key)])

MAX_TEXT_CHARS = 5000


@router.post("/v1/text/normalize")
async def normalize_texts(body: NormalizeRequest, request: Request) -> NormalizeResponse:
    language = body.language.strip().lower()
    if language not in SUPPORTED_LANGUAGES:
        raise ApiError(422, "language must be one of bs, hr, sr", code="unsupported_language", param="language")
    if any(len(t) > MAX_TEXT_CHARS for t in body.texts):
        raise ApiError(422, f"each text must be at most {MAX_TEXT_CHARS} characters", code="invalid_value", param="texts")
    glossary = request.app.state.glossary
    return NormalizeResponse(texts=[normalize(t, language, glossary) if t.strip() else "" for t in body.texts])
