import { ErrorCodes } from '@ditactic/dictation-protocol'
import type { MediaRecorderSourceOptions, RecorderError, RecorderPiece, RecorderResult, RecordingSource, SourceCallbacks } from '../types'
import { PieceCutter } from './pieceCutter'

/** Ordered preference. Chrome/Firefox → webm/opus, Safari → mp4, then ogg. */
export const DEFAULT_MIME_TYPES = [
  'audio/webm;codecs=opus',
  'audio/mp4',
  'audio/ogg;codecs=opus',
  'audio/webm',
  'audio/ogg',
  'audio/mpeg',
  'audio/wav',
]

type MediaRecorderCtor = typeof MediaRecorder

interface PieceRecorder {
  recorder: MediaRecorder
  chunks: Blob[]
}

function recorderCtor(): MediaRecorderCtor | undefined {
  return (globalThis as { MediaRecorder?: MediaRecorderCtor }).MediaRecorder
}

/** First MIME type the browser's `MediaRecorder` accepts, or `undefined` for the browser default. */
export function pickMimeType(candidates: string[] = DEFAULT_MIME_TYPES): string | undefined {
  const ctor = recorderCtor()
  if (!ctor || typeof ctor.isTypeSupported !== 'function') return undefined
  return candidates.find((mime) => {
    try {
      return ctor.isTypeSupported(mime)
    } catch {
      return false
    }
  })
}

export function isMediaRecorderSupported(): boolean {
  return (
    typeof navigator !== 'undefined' &&
    !!navigator.mediaDevices &&
    typeof navigator.mediaDevices.getUserMedia === 'function' &&
    typeof recorderCtor() === 'function'
  )
}

/** Map `getUserMedia`/`MediaRecorder` DOMExceptions to protocol error codes. */
export function mapMediaError(error: unknown): RecorderError {
  const name = (error as { name?: string } | null)?.name ?? ''
  const message = (error as { message?: string } | null)?.message || name || 'Microphone error'
  switch (name) {
    case 'NotAllowedError':
    case 'PermissionDeniedError':
    case 'SecurityError':
      return { code: ErrorCodes.permissionDenied, message, cause: error }
    case 'NotFoundError':
    case 'NotSupportedError':
    case 'OverconstrainedError':
    case 'TypeError':
      return { code: ErrorCodes.unsupported, message, cause: error }
    case 'NotReadableError':
    case 'TrackStartError':
      return { code: ErrorCodes.busy, message, cause: error }
    case 'AbortError':
      return { code: ErrorCodes.interrupted, message, cause: error }
    default:
      if (error && typeof error === 'object' && typeof (error as RecorderError).code === 'string') return error as RecorderError
      return { code: ErrorCodes.unknown, message, cause: error }
  }
}

/** Records with the browser `MediaRecorder` API plus an `AnalyserNode` level meter. */
export class MediaRecorderSource implements RecordingSource {
  readonly isNative = false

  private stream: MediaStream | null = null
  private recorder: MediaRecorder | null = null
  private chunks: Blob[] = []
  private mime = ''
  private audioContext: AudioContext | null = null
  private analyser: AnalyserNode | null = null
  private levelBuffer: Uint8Array<ArrayBuffer> | null = null
  private raf = 0
  private stopping: Promise<RecorderResult> | null = null
  private startedAt = 0
  private pausedAt = 0
  private pausedTotal = 0
  private pieceRecorder: PieceRecorder | null = null
  private pieceIndex = 0
  private pieceStartMs = 0
  private cutter: PieceCutter | null = null
  private sampler: ReturnType<typeof setInterval> | null = null
  private emitChain: Promise<void> = Promise.resolve()
  private piecesCancelled = false

  constructor(
    private readonly callbacks: SourceCallbacks,
    private readonly options: MediaRecorderSourceOptions = {},
  ) {}

  async start(): Promise<void> {
    if (!isMediaRecorderSupported()) {
      throw { code: ErrorCodes.unsupported, message: 'MediaRecorder or getUserMedia is not available' } satisfies RecorderError
    }
    try {
      this.stream = await navigator.mediaDevices.getUserMedia({
        audio: { echoCancellation: true, noiseSuppression: true, channelCount: 1, ...(this.options.constraints ?? {}) },
      })
    } catch (error) {
      throw mapMediaError(error)
    }

    const Ctor = recorderCtor() as MediaRecorderCtor
    const mime = pickMimeType(this.options.mimeTypes)
    try {
      this.recorder = mime ? new Ctor(this.stream, { mimeType: mime }) : new Ctor(this.stream)
    } catch (error) {
      this.releaseStream()
      throw mapMediaError(error)
    }

    this.mime = this.recorder.mimeType || mime || ''
    this.chunks = []
    this.stopping = null
    this.recorder.addEventListener('dataavailable', (event) => {
      const data = (event as BlobEvent).data
      if (data && data.size > 0) this.chunks.push(data)
    })
    this.recorder.addEventListener('error', (event) => {
      const err = (event as { error?: { message?: string } }).error
      this.callbacks.onError({ code: ErrorCodes.unknown, message: err?.message || 'MediaRecorder error', cause: err })
    })

    this.recorder.start(this.options.timesliceMs ?? 1000)
    this.startedAt = Date.now()
    this.pausedTotal = 0
    this.startMeter()
    this.startPieces()
  }

  pause(): void {
    if (this.recorder && this.recorder.state === 'recording') {
      this.recorder.pause()
      if (this.pieceRecorder?.recorder.state === 'recording') this.pieceRecorder.recorder.pause()
      this.pausedAt = Date.now()
    }
  }

  resume(): void {
    if (this.recorder && this.recorder.state === 'paused') {
      this.recorder.resume()
      if (this.pieceRecorder?.recorder.state === 'paused') this.pieceRecorder.recorder.resume()
      this.pausedTotal += Date.now() - this.pausedAt
    }
  }

  stop(): Promise<RecorderResult> {
    if (this.stopping) return this.stopping
    const recorder = this.recorder
    if (!recorder) {
      return Promise.reject({ code: ErrorCodes.notRecording, message: 'Not recording' } satisfies RecorderError)
    }
    if (recorder.state === 'paused') this.pausedTotal += Date.now() - this.pausedAt
    const durationMs = Math.max(0, Date.now() - this.startedAt - this.pausedTotal)
    this.stopPieces(durationMs)

    this.stopping = new Promise<RecorderResult>((resolve) => {
      const finish = () => {
        const type = this.mime || this.chunks[0]?.type || ''
        const blob = new Blob(this.chunks, type ? { type } : undefined)
        const pending = this.emitChain
        this.cleanup()
        void pending.then(() => resolve({ blob, mime: blob.type || type, durationMs }))
      }
      if (recorder.state === 'inactive') {
        finish()
        return
      }
      recorder.addEventListener('stop', finish, { once: true })
      try {
        recorder.stop()
      } catch {
        finish()
      }
    })
    return this.stopping
  }

  cancel(): void {
    this.piecesCancelled = true
    this.discardPieceRecorder()
    const recorder = this.recorder
    if (recorder && recorder.state !== 'inactive') {
      try {
        recorder.stop()
      } catch {
        /* ignore */
      }
    }
    this.cleanup()
    this.chunks = []
  }

  private takeClock(): number {
    return Math.max(0, Date.now() - this.startedAt - this.pausedTotal)
  }

  private startPieces(): void {
    const options = this.options.pieces
    if (!options || !this.callbacks.onPiece || !this.stream) return
    this.piecesCancelled = false
    this.emitChain = Promise.resolve()
    this.pieceIndex = 0
    this.pieceStartMs = 0
    try {
      this.pieceRecorder = this.newPieceRecorder()
    } catch {
      this.pieceRecorder = null
      return
    }
    this.cutter = new PieceCutter(options)
    this.cutter.start(0)
    this.sampler = setInterval(() => this.samplePieces(), 100)
  }

  private newPieceRecorder(): PieceRecorder {
    const Ctor = recorderCtor() as MediaRecorderCtor
    const recorder = this.mime ? new Ctor(this.stream as MediaStream, { mimeType: this.mime }) : new Ctor(this.stream as MediaStream)
    const piece: PieceRecorder = { recorder, chunks: [] }
    recorder.addEventListener('dataavailable', (event) => {
      const data = (event as BlobEvent).data
      if (data && data.size > 0) piece.chunks.push(data)
    })
    recorder.addEventListener('error', () => {
      if (piece === this.pieceRecorder) this.breakPieces()
    })
    recorder.start()
    return piece
  }

  private samplePieces(): void {
    if (!this.pieceRecorder || !this.cutter || this.recorder?.state !== 'recording') return
    const now = this.takeClock()
    if (this.cutter.sample(this.readLevel(), now)) this.cut(now)
  }

  private cut(now: number): void {
    const previous = this.pieceRecorder
    if (!previous) return
    let next: PieceRecorder
    try {
      next = this.newPieceRecorder()
    } catch {
      this.stopSampling()
      return
    }
    this.pieceRecorder = next
    this.queuePiece(previous, { index: this.pieceIndex, offsetMs: this.pieceStartMs, durationMs: now - this.pieceStartMs, last: false })
    this.pieceIndex += 1
    this.pieceStartMs = now
    this.cutter?.start(now)
  }

  private stopPieces(now: number): void {
    this.stopSampling()
    const current = this.pieceRecorder
    this.pieceRecorder = null
    if (!current) return
    if (this.pieceIndex === 0) {
      this.stopQuietly(current)
      return
    }
    this.queuePiece(current, { index: this.pieceIndex, offsetMs: this.pieceStartMs, durationMs: Math.max(0, now - this.pieceStartMs), last: true })
  }

  private queuePiece({ recorder, chunks }: PieceRecorder, info: Omit<RecorderPiece, 'blob' | 'mime'>): void {
    const collected = new Promise<Blob>((resolve) => {
      const done = () => resolve(new Blob(chunks, this.mime ? { type: this.mime } : undefined))
      if (recorder.state === 'inactive') {
        done()
        return
      }
      recorder.addEventListener('stop', done, { once: true })
      try {
        recorder.stop()
      } catch {
        done()
      }
    })
    this.emitChain = this.emitChain.then(async () => {
      const blob = await collected
      if (this.piecesCancelled) return
      this.callbacks.onPiece?.({ ...info, blob, mime: blob.type || this.mime })
    })
  }

  private breakPieces(): void {
    const hadPieces = this.pieceIndex > 0
    this.piecesCancelled = true
    this.discardPieceRecorder()
    if (hadPieces) this.callbacks.onPiecesFailed?.()
  }

  private discardPieceRecorder(): void {
    this.stopSampling()
    const current = this.pieceRecorder
    this.pieceRecorder = null
    if (current) this.stopQuietly(current)
  }

  private stopQuietly({ recorder }: PieceRecorder): void {
    if (recorder.state === 'inactive') return
    try {
      recorder.stop()
    } catch {
      return
    }
  }

  private stopSampling(): void {
    if (this.sampler) clearInterval(this.sampler)
    this.sampler = null
  }

  private readLevel(): number | null {
    if (!this.analyser || !this.levelBuffer) return null
    this.analyser.getByteTimeDomainData(this.levelBuffer)
    let sum = 0
    for (let i = 0; i < this.levelBuffer.length; i += 1) {
      const v = (this.levelBuffer[i] - 128) / 128
      sum += v * v
    }
    return Math.min(1, Math.sqrt(sum / this.levelBuffer.length) * 4)
  }

  private startMeter(): void {
    const Ctx =
      (globalThis as { AudioContext?: typeof AudioContext }).AudioContext ||
      (globalThis as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext
    if (!Ctx || !this.stream || typeof requestAnimationFrame !== 'function') return
    try {
      const context = new Ctx()
      const analyser = context.createAnalyser()
      analyser.fftSize = 1024
      context.createMediaStreamSource(this.stream).connect(analyser)
      this.analyser = analyser
      this.levelBuffer = new Uint8Array(analyser.fftSize)
      this.audioContext = context
      const tick = () => {
        if (!this.audioContext) return
        this.callbacks.onLevel(this.readLevel() ?? 0)
        this.raf = requestAnimationFrame(tick)
      }
      this.raf = requestAnimationFrame(tick)
    } catch {
      this.audioContext = null
    }
  }

  private releaseStream(): void {
    if (this.stream) {
      for (const track of this.stream.getTracks()) {
        try {
          track.stop()
        } catch {
          /* ignore */
        }
      }
    }
    this.stream = null
  }

  private cleanup(): void {
    this.stopSampling()
    if (this.raf && typeof cancelAnimationFrame === 'function') cancelAnimationFrame(this.raf)
    this.raf = 0
    this.analyser = null
    this.levelBuffer = null
    if (this.audioContext) {
      const ctx = this.audioContext
      this.audioContext = null
      try {
        void ctx.close().catch(() => undefined)
      } catch {
        /* ignore */
      }
    }
    this.releaseStream()
    this.recorder = null
    this.callbacks.onLevel(0)
  }
}
