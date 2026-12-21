import type { PieceOptions } from '../types'

export const DEFAULT_PIECE_OPTIONS: Required<PieceOptions> = { minMs: 20_000, maxMs: 45_000, silenceMs: 500 }

const HISTORY = 100
const MIN_THRESHOLD = 0.06
const MAX_THRESHOLD = 0.3

export class PieceCutter {
  private readonly options: Required<PieceOptions>
  private pieceStart = 0
  private quietSince: number | null = null
  private history: number[] = []

  constructor(options: PieceOptions = {}) {
    this.options = { ...DEFAULT_PIECE_OPTIONS, ...options }
  }

  start(nowMs: number): void {
    this.pieceStart = nowMs
    this.quietSince = null
  }

  sample(level: number | null, nowMs: number): boolean {
    const length = nowMs - this.pieceStart
    if (length >= this.options.maxMs) return true

    if (level === null || !Number.isFinite(level)) {
      this.quietSince = null
      return false
    }

    this.history.push(level)
    if (this.history.length > HISTORY) this.history.shift()

    if (level > this.threshold()) {
      this.quietSince = null
      return false
    }

    this.quietSince ??= nowMs
    return length >= this.options.minMs && nowMs - this.quietSince >= this.options.silenceMs
  }

  private threshold(): number {
    const sorted = [...this.history].sort((a, b) => a - b)
    const floor = sorted[Math.floor((sorted.length - 1) * 0.1)] ?? 0
    return Math.max(MIN_THRESHOLD, Math.min(floor * 2, MAX_THRESHOLD))
  }
}
