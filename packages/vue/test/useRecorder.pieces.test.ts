import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useRecorder } from '../src/recorder/useRecorder'
import type { RecorderPiece } from '../src/types'
import { FakeMediaRecorder, flush, installFakeMedia, uninstallFakeMedia } from './helpers/fakes'

function setup(extra: Record<string, unknown> = {}) {
  installFakeMedia()
  const pieces: RecorderPiece[] = []
  const events: string[] = []
  const onPiecesFailed = vi.fn()
  const rec = useRecorder({
    source: 'media',
    pieces: {},
    onPiece: (piece) => {
      pieces.push(piece)
      events.push(`piece:${piece.index}`)
    },
    onPiecesFailed,
    ...extra,
  })
  return { rec, pieces, events, onPiecesFailed }
}

describe('useRecorder pieces', () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    vi.useRealTimers()
    uninstallFakeMedia()
  })

  it('cuts a piece at maxMs, starting the next recorder before stopping the old one', async () => {
    const { rec, pieces } = setup()
    await rec.start()
    expect(FakeMediaRecorder.instances).toHaveLength(2)

    vi.advanceTimersByTime(45_100)
    await flush()

    expect(FakeMediaRecorder.instances).toHaveLength(3)
    expect(FakeMediaRecorder.log).toEqual(['start:0', 'start:1', 'start:2', 'stop:1'])
    expect(pieces).toHaveLength(1)
    expect(pieces[0]).toMatchObject({ index: 0, offsetMs: 0, last: false, mime: 'audio/webm;codecs=opus' })
    expect(pieces[0].durationMs).toBeGreaterThanOrEqual(45_000)
    expect(pieces[0].durationMs).toBeLessThan(45_200)
    expect(pieces[0].blob.size).toBeGreaterThan(0)
    await rec.stop()
  })

  it('delivers the last piece before stop() resolves', async () => {
    const { rec, pieces, events } = setup()
    await rec.start()
    vi.advanceTimersByTime(45_100)
    await flush()
    vi.advanceTimersByTime(5_000)

    const result = await rec.stop()
    events.push('stopped')

    expect(events).toEqual(['piece:0', 'piece:1', 'stopped'])
    expect(pieces[1].last).toBe(true)
    expect(pieces[1].offsetMs).toBe(pieces[0].durationMs)
    expect(pieces[1].durationMs).toBeGreaterThanOrEqual(4_900)
    expect(pieces[1].durationMs).toBeLessThan(5_200)
    expect(result.blob.size).toBeGreaterThan(0)
  })

  it('sends no pieces for a take shorter than one piece', async () => {
    const { rec, pieces } = setup()
    await rec.start()
    vi.advanceTimersByTime(10_000)
    const result = await rec.stop()
    await flush()

    expect(pieces).toHaveLength(0)
    expect(result.blob.size).toBeGreaterThan(0)
    expect(FakeMediaRecorder.instances[1].state).toBe('inactive')
  })

  it('records normally when the browser refuses a second recorder', async () => {
    installFakeMedia()
    FakeMediaRecorder.refuse = (count) => count >= 1
    const pieces: RecorderPiece[] = []
    const rec = useRecorder({ source: 'media', pieces: {}, onPiece: (p) => pieces.push(p) })

    await expect(rec.start()).resolves.toBe(true)
    vi.advanceTimersByTime(60_000)
    const result = await rec.stop()
    await flush()

    expect(pieces).toHaveLength(0)
    expect(result.blob.size).toBeGreaterThan(0)
  })

  it('leaves paused time out of piece offsets and lengths', async () => {
    const { rec, pieces } = setup()
    await rec.start()
    vi.advanceTimersByTime(30_000)
    rec.pause()
    expect(FakeMediaRecorder.instances[1].state).toBe('paused')
    vi.advanceTimersByTime(60_000)
    rec.resume()
    vi.advanceTimersByTime(15_100)
    await flush()

    expect(pieces).toHaveLength(1)
    expect(pieces[0].durationMs).toBeLessThan(45_200)
    await rec.stop()
  })

  it('emits nothing after cancel', async () => {
    const { rec, pieces } = setup()
    await rec.start()
    vi.advanceTimersByTime(45_100)
    await flush()
    vi.advanceTimersByTime(3_000)
    rec.cancel()
    await flush()
    vi.advanceTimersByTime(60_000)
    await flush()

    expect(pieces).toHaveLength(1)
  })

  it('reports broken pieces when the piece recorder fails after a cut', async () => {
    const { rec, pieces, onPiecesFailed } = setup()
    await rec.start()
    vi.advanceTimersByTime(45_100)
    await flush()
    FakeMediaRecorder.instances[2].fail()
    vi.advanceTimersByTime(60_000)
    await rec.stop()
    await flush()

    expect(onPiecesFailed).toHaveBeenCalledTimes(1)
    expect(pieces).toHaveLength(1)
  })

  it('does not run a piece recorder without pieces enabled', async () => {
    installFakeMedia()
    const rec = useRecorder({ source: 'media' })
    await rec.start()
    expect(FakeMediaRecorder.instances).toHaveLength(1)
    await rec.stop()
  })
})
