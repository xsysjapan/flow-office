import { describe, expect, it } from 'vitest'
import { chunkIds } from './chunkIds'

function idsOf(count: number): string[] {
  return Array.from({ length: count }, (_, i) => `id-${i + 1}`)
}

describe('chunkIds', () => {
  it('returns no chunks for an empty list', () => {
    expect(chunkIds([])).toEqual([])
  })

  it('returns one chunk with one item for a single id', () => {
    expect(chunkIds(['a'])).toEqual([['a']])
  })

  it('keeps 100 ids in a single chunk', () => {
    const chunks = chunkIds(idsOf(100))
    expect(chunks).toHaveLength(1)
    expect(chunks[0]).toHaveLength(100)
  })

  it('splits 101 ids into 100 and 1', () => {
    const chunks = chunkIds(idsOf(101))
    expect(chunks.map((chunk) => chunk.length)).toEqual([100, 1])
    expect(chunks[1]).toEqual(['id-101'])
  })

  it('splits 1000 ids into ten chunks of 100', () => {
    const chunks = chunkIds(idsOf(1000))
    expect(chunks).toHaveLength(10)
    expect(chunks.every((chunk) => chunk.length === 100)).toBe(true)
  })

  it('removes duplicate ids so that no id appears in two chunks', () => {
    const chunks = chunkIds(['a', 'b', 'a', 'c', 'b'])
    expect(chunks).toEqual([['a', 'b', 'c']])
  })

  it('removes duplicates before splitting', () => {
    const ids = [...idsOf(100), ...idsOf(100)]
    const chunks = chunkIds(ids)
    expect(chunks.map((chunk) => chunk.length)).toEqual([100])
  })

  it('accepts a custom chunk size', () => {
    expect(chunkIds(['a', 'b', 'c'], 2)).toEqual([['a', 'b'], ['c']])
  })
})
