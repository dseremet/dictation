import { describe, expect, it } from 'vitest'
import { PieceCutter } from '../src/recorder/pieceCutter'

function run(cutter: PieceCutter, from: number, to: number, step: number, level: (t: number) => number | null): number | null {
  for (let t = from; t <= to; t += step) {
    if (cutter.sample(level(t), t)) return t
  }
  return null
}

describe('PieceCutter', () => {
  it('never cuts before minMs even when it is quiet', () => {
    const cutter = new PieceCutter()
    cutter.start(0)
    expect(run(cutter, 0, 19_900, 100, () => 0.01)).toBeNull()
  })

  it('cuts after 500 ms of quiet once the piece is 20 s long', () => {
    const cutter = new PieceCutter()
    cutter.start(0)
    const cut = run(cutter, 0, 30_000, 100, (t) => (t < 22_000 ? (t % 400 < 100 ? 0.05 : 0.6) : 0.01))
    expect(cut).toBeGreaterThanOrEqual(22_500)
    expect(cut).toBeLessThanOrEqual(22_700)
  })

  it('ignores a dip shorter than 500 ms', () => {
    const cutter = new PieceCutter()
    cutter.start(0)
    const cut = run(cutter, 0, 44_000, 100, (t) => (t >= 25_000 && t < 25_300 ? 0.01 : 0.6))
    expect(cut).toBeNull()
  })

  it('cuts at maxMs while the doctor keeps talking', () => {
    const cutter = new PieceCutter()
    cutter.start(0)
    expect(run(cutter, 0, 60_000, 100, () => 0.7)).toBe(45_000)
  })

  it('still cuts with one sample per second (background tab)', () => {
    const cutter = new PieceCutter()
    cutter.start(0)
    expect(run(cutter, 0, 40_000, 1000, (t) => (t < 24_000 ? 0.6 : 0.01))).toBe(25_000)
  })

  it('without a level only cuts at maxMs', () => {
    const cutter = new PieceCutter()
    cutter.start(0)
    expect(run(cutter, 0, 60_000, 100, () => null)).toBe(45_000)
  })

  it('measures quiet against the room noise', () => {
    const cutter = new PieceCutter()
    cutter.start(0)
    const noisy = (t: number) => (t < 23_000 ? (t % 300 < 100 ? 0.15 : 0.7) : 0.16)
    const cut = run(cutter, 0, 40_000, 100, noisy)
    expect(cut).toBeGreaterThanOrEqual(23_500)
    expect(cut).toBeLessThanOrEqual(23_700)
  })

  it('starts counting again after a cut', () => {
    const cutter = new PieceCutter({ minMs: 1000, maxMs: 5000, silenceMs: 200 })
    cutter.start(0)
    expect(run(cutter, 0, 10_000, 100, () => 0.7)).toBe(5000)
    cutter.start(5000)
    expect(run(cutter, 5100, 20_000, 100, () => 0.7)).toBe(10_000)
  })
})
