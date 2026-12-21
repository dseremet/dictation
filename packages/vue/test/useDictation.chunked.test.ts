import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useDictation } from '../src/useDictation'
import type { HttpAdapter, RecorderPiece, Recording } from '../src/types'
import { createFakeSource, endpoints, makeRecording } from './helpers/fakes'

const chunkedEndpoints = {
  ...endpoints,
  parts: (uuid: string) => `/dict/${uuid}/parts`,
  finish: (uuid: string) => `/dict/${uuid}/finish`,
}

interface Call {
  method: string
  url: string
  body?: unknown
}

function createServer(overrides: { create?: () => unknown; part?: (form: FormData) => unknown; finish?: () => unknown; show?: () => unknown; upload?: () => unknown } = {}) {
  const calls: Call[] = []
  const http: HttpAdapter = {
    post: vi.fn(async (url: string, body?: unknown) => {
      calls.push({ method: 'post', url, body })
      const form = body as FormData
      if (url === '/dict' && form?.get('chunked') === '1') {
        return { data: (overrides.create ?? (() => ({ data: makeRecording({ uuid: 'u-1', status: 'recording' as never, transcript: null, final_text: null }) })))() as never }
      }
      if (url === '/dict') {
        return { data: (overrides.upload ?? (() => ({ data: makeRecording({ uuid: 'single', status: 'done' }) })))() as never }
      }
      if (url.endsWith('/parts')) {
        return { data: (overrides.part ?? (() => ({ data: { index: Number(form.get('index')), status: 'pending' } })))(form) as never }
      }
      if (url.endsWith('/finish')) {
        return { data: (overrides.finish ?? (() => ({ data: makeRecording({ uuid: 'u-1', status: 'processing', transcript: null, final_text: null }) })))() as never }
      }
      throw new Error(`unexpected POST ${url}`)
    }),
    get: vi.fn(async (url: string) => {
      calls.push({ method: 'get', url })
      return { data: (overrides.show ?? (() => ({ data: makeRecording({ uuid: 'u-1', status: 'done', final_text: 'Gotov tekst.' }) })))() as never }
    }),
    patch: vi.fn(async () => ({ data: null as never })),
    delete: vi.fn(async (url: string) => {
      calls.push({ method: 'delete', url })
      return { data: null as never }
    }),
  }
  const posts = (suffix: string) => calls.filter((c) => c.method === 'post' && c.url.endsWith(suffix))
  return { http, calls, posts }
}

function piece(index: number, last = false): RecorderPiece {
  return {
    index,
    blob: new Blob([`piece-${index}`], { type: 'audio/webm' }),
    mime: 'audio/webm',
    offsetMs: index * 25_000,
    durationMs: 25_000,
    last,
  }
}

async function drain(ms = 0): Promise<void> {
  await vi.advanceTimersByTimeAsync(ms)
  for (let i = 0; i < 5; i += 1) await Promise.resolve()
}

describe('useDictation chunked', () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  function setup(server = createServer(), extra: Record<string, unknown> = {}) {
    const fake = createFakeSource()
    let marks = ''
    const d = useDictation({
      http: server.http,
      endpoints: chunkedEndpoints,
      chunked: true,
      language: 'bs',
      context: () => ({ question_key: 'anamneza', marks }),
      recordable: () => ({ type: 'note', id: 5 }),
      recorder: { source: fake.factory, warnBeforeUnload: false },
      ...extra,
    })
    return { d, fake, server, setMarks: (value: string) => (marks = value) }
  }

  it('opens the take on the first piece and uploads the pieces in order', async () => {
    const { d, fake, server } = setup()
    await d.start()
    fake.callbacks!.onPiece!(piece(0))
    fake.callbacks!.onPiece!(piece(1))
    await drain()

    const [create, part0, part1] = server.calls.filter((c) => c.method === 'post')
    const open = create.body as FormData
    expect(create.url).toBe('/dict')
    expect(open.get('chunked')).toBe('1')
    expect(open.has('audio')).toBe(false)
    expect(open.get('language')).toBe('bs')
    expect(open.get('context[question_key]')).toBe('anamneza')
    expect(open.get('recordable_type')).toBe('note')
    expect(open.get('recordable_id')).toBe('5')

    expect(part0.url).toBe('/dict/u-1/parts')
    expect((part0.body as FormData).get('index')).toBe('0')
    expect((part0.body as FormData).get('offset_ms')).toBe('0')
    expect((part0.body as FormData).get('duration_ms')).toBe('25000')
    expect((part0.body as FormData).get('audio')).toBeInstanceOf(Blob)
    expect((part1.body as FormData).get('index')).toBe('1')
    expect((part1.body as FormData).get('offset_ms')).toBe('25000')

    expect(d.recording.value).toBeNull()
    expect(d.phase.value).toBe('recording')
    d.cancel()
  })

  it('finishes with the full take, the part count and fresh context, then waits for the text', async () => {
    const { d, fake, server, setMarks } = setup()
    await d.start()
    fake.callbacks!.onPiece!(piece(0))
    fake.callbacks!.onPiece!(piece(1))
    setMarks('12.4,30.1')
    fake.callbacks!.onPiece!(piece(2, true))

    const finishing = d.finish()
    await drain(10_000)
    const final = await finishing

    const finish = server.posts('/finish')
    expect(finish).toHaveLength(1)
    const form = finish[0].body as FormData
    expect(form.get('audio')).toBeInstanceOf(Blob)
    expect(form.get('parts')).toBe('3')
    expect(form.get('duration_ms')).toBe('4200')
    expect(form.get('context[marks]')).toBe('12.4,30.1')
    expect(form.has('fallback')).toBe(false)
    expect(server.posts('/parts')).toHaveLength(3)
    expect(final?.status).toBe('done')
    expect(d.transcript.value).toBe('Gotov tekst.')
    expect(d.phase.value).toBe('done')
  })

  it('asks for the whole-file fallback when a piece fails three times', async () => {
    const server = createServer({
      part: (form) => {
        if (form.get('index') === '1') throw new Error('network down')
        return { data: { index: Number(form.get('index')), status: 'pending' } }
      },
    })
    const { d, fake } = setup(server)
    await d.start()
    fake.callbacks!.onPiece!(piece(0))
    fake.callbacks!.onPiece!(piece(1))
    fake.callbacks!.onPiece!(piece(2, true))
    await drain(10_000)

    const finishing = d.finish()
    await drain(10_000)
    await finishing

    expect(server.posts('/parts').filter((c) => (c.body as FormData).get('index') === '1')).toHaveLength(3)
    expect(server.posts('/parts').filter((c) => (c.body as FormData).get('index') === '2')).toHaveLength(0)
    expect((server.posts('/finish')[0].body as FormData).get('fallback')).toBe('1')
  })

  it('asks for the fallback when the recorder reports broken pieces', async () => {
    const { d, fake, server } = setup()
    await d.start()
    fake.callbacks!.onPiece!(piece(0))
    await drain()
    fake.callbacks!.onPiecesFailed!()

    const finishing = d.finish()
    await drain(10_000)
    await finishing

    expect((server.posts('/finish')[0].body as FormData).get('fallback')).toBe('1')
  })

  it('falls back to one upload when the take cannot be opened', async () => {
    const server = createServer({
      create: () => {
        throw new Error('422 disabled')
      },
    })
    const { d, fake } = setup(server)
    await d.start()
    fake.callbacks!.onPiece!(piece(0))
    fake.callbacks!.onPiece!(piece(1, true))

    const finishing = d.finish()
    await drain(10_000)
    const final = await finishing

    expect(server.posts('/parts')).toHaveLength(0)
    expect(server.posts('/finish')).toHaveLength(0)
    const single = server.calls.filter((c) => c.method === 'post' && c.url === '/dict' && (c.body as FormData).has('audio'))
    expect(single).toHaveLength(1)
    expect(final?.uuid).toBe('single')
  })

  it('uses the single upload for a take without pieces', async () => {
    const { d, server } = setup()
    await d.start()
    const final = await d.finish()

    expect(server.calls.filter((c) => c.method === 'post')).toHaveLength(1)
    expect((server.calls[0].body as FormData).has('audio')).toBe(true)
    expect((server.calls[0].body as FormData).has('chunked')).toBe(false)
    expect(final?.uuid).toBe('single')
  })

  it('deletes the open take on cancel', async () => {
    const { d, fake, server } = setup()
    await d.start()
    fake.callbacks!.onPiece!(piece(0))
    await drain()

    d.cancel()
    await drain()

    expect(server.calls.filter((c) => c.method === 'delete').map((c) => c.url)).toEqual(['/dict/u-1'])
  })

  it('does not delete a finished take on reset', async () => {
    const { d, fake, server } = setup()
    await d.start()
    fake.callbacks!.onPiece!(piece(0))
    fake.callbacks!.onPiece!(piece(1, true))
    const finishing = d.finish()
    await drain(10_000)
    await finishing

    d.reset()
    await drain()

    expect(server.calls.filter((c) => c.method === 'delete')).toHaveLength(0)
  })

  it('reports transcribed progress while recording', async () => {
    const server = createServer({ show: () => ({ data: makeRecording({ uuid: 'u-1', status: 'recording' as never, transcribed_ms: 25_000 } as Partial<Recording>) }) })
    const { d, fake } = setup(server)
    await d.start()
    expect(d.transcribedMs.value).toBe(0)
    fake.callbacks!.onPiece!(piece(0))
    await drain()
    await drain(5_000)

    expect(d.transcribedMs.value).toBe(25_000)
    d.cancel()
  })

  it('ignores pieces when the endpoints for parts are missing', async () => {
    const server = createServer()
    const fake = createFakeSource()
    const d = useDictation({ http: server.http, endpoints, chunked: true, recorder: { source: fake.factory, warnBeforeUnload: false } })
    await d.start()
    fake.callbacks!.onPiece?.(piece(0))
    await drain()
    await d.finish()

    expect(server.posts('/parts')).toHaveLength(0)
    expect(server.calls.filter((c) => c.method === 'post')).toHaveLength(1)
  })
})
