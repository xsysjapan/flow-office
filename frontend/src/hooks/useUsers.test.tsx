import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { renderHook, waitFor } from '@testing-library/react'
import type { ReactNode } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import * as usersApi from '../api/users'
import type { UserSearchResult } from '../api/types'
import { useUsersByIds } from './useUsers'

function idsOf(count: number): string[] {
  return Array.from({ length: count }, (_, i) => `user-${i + 1}`)
}

/** 渡されたIDの社員をそのまま返すsearchUsers(実APIの振る舞いを模す。per_page省略時は件数ぶん返る)。 */
function fakeSearchUsers(...args: Parameters<typeof usersApi.searchUsers>) {
  const ids = args[3] ?? []
  const data: UserSearchResult[] = ids.map((id) => ({
    id,
    name: `社員${id}`,
    email: `${id}@example.com`,
    department: null,
    job_title: null,
  }))
  return Promise.resolve({
    data,
    meta: { current_page: 1, last_page: 1, total: data.length },
    links: { next: null, prev: null },
  })
}

function renderByIdsHook(ids: string[]) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  const wrapper = ({ children }: { children: ReactNode }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>
  return renderHook(() => useUsersByIds(ids), { wrapper })
}

describe('useUsersByIds', () => {
  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('does not request anything when ids is empty', () => {
    const spy = vi.spyOn(usersApi, 'searchUsers').mockImplementation(fakeSearchUsers)
    const { result } = renderByIdsHook([])
    expect(result.current.fetchStatus).toBe('idle')
    expect(spy).not.toHaveBeenCalled()
  })

  it('splits 250 ids into 100, 100 and 50 requests and merges all results', async () => {
    const spy = vi.spyOn(usersApi, 'searchUsers').mockImplementation(fakeSearchUsers)
    const ids = idsOf(250)
    const { result } = renderByIdsHook(ids)

    await waitFor(() => expect(result.current.isSuccess).toBe(true))

    expect(spy).toHaveBeenCalledTimes(3)
    expect(spy.mock.calls.map((call) => call[3]?.length)).toEqual([100, 100, 50])
    expect(spy.mock.calls.every((call) => call[0] === undefined && call[1] === undefined && call[2] === undefined)).toBe(true)
    expect(result.current.data?.data).toHaveLength(250)
    expect(result.current.data?.data.map((user) => user.id)).toEqual(ids)
    expect(result.current.data?.meta.total).toBe(250)
  })

  it('requests 10 times for 1000 ids', async () => {
    const spy = vi.spyOn(usersApi, 'searchUsers').mockImplementation(fakeSearchUsers)
    const { result } = renderByIdsHook(idsOf(1000))

    await waitFor(() => expect(result.current.isSuccess).toBe(true))

    expect(spy).toHaveBeenCalledTimes(10)
    expect(result.current.data?.data).toHaveLength(1000)
  })

  it('requests each duplicated id only once', async () => {
    const spy = vi.spyOn(usersApi, 'searchUsers').mockImplementation(fakeSearchUsers)
    const { result } = renderByIdsHook(['user-1', 'user-2', 'user-1'])

    await waitFor(() => expect(result.current.isSuccess).toBe(true))

    expect(spy).toHaveBeenCalledTimes(1)
    expect(spy.mock.calls[0][3]).toEqual(['user-1', 'user-2'])
    expect(result.current.data?.data.map((user) => user.id)).toEqual(['user-1', 'user-2'])
  })

  it('becomes an error when any one chunk fails, without returning partial results', async () => {
    vi.spyOn(usersApi, 'searchUsers').mockImplementation((...args) => {
      const chunk = args[3] ?? []
      if (chunk.includes('user-150')) {
        return Promise.reject(new Error('422'))
      }
      return fakeSearchUsers(...args)
    })
    const { result } = renderByIdsHook(idsOf(250))

    await waitFor(() => expect(result.current.isError).toBe(true))

    expect(result.current.data).toBeUndefined()
  })
})
