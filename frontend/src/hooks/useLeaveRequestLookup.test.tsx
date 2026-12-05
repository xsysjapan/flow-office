import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { renderHook, waitFor } from '@testing-library/react'
import type { ReactNode } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import * as compensatoryLeaveApi from '../api/compensatoryLeave'
import { ApiError } from '../api/client'
import * as paidLeaveApi from '../api/paidLeave'
import * as specialLeaveApi from '../api/specialLeave'
import type { CompensatoryLeaveRequest, PaidLeaveRequest, SpecialLeaveRequest } from '../api/types'
import { fetchMyLeaveRequest, useMyLeaveRequestLookup } from './useLeaveRequestLookup'

function createWrapper() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return function Wrapper({ children }: { children: ReactNode }) {
    return <QueryClientProvider client={queryClient}>{children}</QueryClientProvider>
  }
}

const paidRequest = { id: 'paid-1', status: 'approved', dates: ['2026-08-10'], cancellation: null } as unknown as PaidLeaveRequest

afterEach(() => {
  vi.restoreAllMocks()
})

describe('fetchMyLeaveRequest', () => {
  it('fetches one request by id with the individual GET and never walks the list', async () => {
    const getOne = vi.spyOn(paidLeaveApi, 'fetchPaidLeaveRequest').mockResolvedValue(paidRequest)
    const list = vi.spyOn(paidLeaveApi, 'fetchMyPaidLeaveRequests')

    await expect(fetchMyLeaveRequest('paid', 'paid-1')).resolves.toEqual(paidRequest)
    expect(getOne).toHaveBeenCalledWith('paid-1')
    expect(list).not.toHaveBeenCalled()
  })

  it('uses the special leave and compensatory leave individual GETs for their kinds', async () => {
    const special = { id: 'special-1' } as unknown as SpecialLeaveRequest
    const compensatory = { id: 'comp-1' } as unknown as CompensatoryLeaveRequest
    const specialGet = vi.spyOn(specialLeaveApi, 'fetchSpecialLeaveRequest').mockResolvedValue(special)
    const compensatoryGet = vi.spyOn(compensatoryLeaveApi, 'fetchCompensatoryLeaveRequest').mockResolvedValue(compensatory)

    await expect(fetchMyLeaveRequest('special', 'special-1')).resolves.toEqual(special)
    await expect(fetchMyLeaveRequest('compensatory', 'comp-1')).resolves.toEqual(compensatory)
    expect(specialGet).toHaveBeenCalledWith('special-1')
    expect(compensatoryGet).toHaveBeenCalledWith('comp-1')
  })

  it('returns null for a 404 (a request of another user, or an unknown id)', async () => {
    vi.spyOn(paidLeaveApi, 'fetchPaidLeaveRequest').mockRejectedValue(new ApiError(404, 'Not Found'))

    await expect(fetchMyLeaveRequest('paid', 'other')).resolves.toBeNull()
  })

  it('rethrows other errors', async () => {
    vi.spyOn(paidLeaveApi, 'fetchPaidLeaveRequest').mockRejectedValue(new ApiError(500, 'Server Error'))

    await expect(fetchMyLeaveRequest('paid', 'paid-1')).rejects.toBeInstanceOf(ApiError)
  })
})

describe('useMyLeaveRequestLookup', () => {
  it('returns the request fetched by id', async () => {
    vi.spyOn(paidLeaveApi, 'fetchPaidLeaveRequest').mockResolvedValue(paidRequest)

    const { result } = renderHook(() => useMyLeaveRequestLookup('paid', 'paid-1'), { wrapper: createWrapper() })

    await waitFor(() => expect(result.current.isSuccess).toBe(true))
    expect(result.current.data).toEqual(paidRequest)
  })

  it('does not fetch when there is no id', () => {
    const getOne = vi.spyOn(paidLeaveApi, 'fetchPaidLeaveRequest')

    const { result } = renderHook(() => useMyLeaveRequestLookup('paid', null), { wrapper: createWrapper() })

    expect(result.current.fetchStatus).toBe('idle')
    expect(getOne).not.toHaveBeenCalled()
  })
})
