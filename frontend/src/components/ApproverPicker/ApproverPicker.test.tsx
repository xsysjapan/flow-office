import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, describe, expect, it, vi } from 'vitest'
import * as usersApi from '../../api/users'
import type { Paginated, UserSearchResult } from '../../api/types'
import { ApproverPicker } from './ApproverPicker'

const approver: UserSearchResult = {
  id: 'approver-1',
  name: '承認者花子',
  email: 'hanako@example.com',
  department: null,
  job_title: null,
}

const paginated: Paginated<UserSearchResult> = {
  data: [approver],
  meta: { current_page: 1, last_page: 1, total: 1 },
  links: { next: null, prev: null },
}

function renderPicker(onChange = vi.fn(), permission?: string) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginated)
  render(
    <QueryClientProvider client={queryClient}>
      <ApproverPicker id="approver" value={undefined} onChange={onChange} permission={permission} />
    </QueryClientProvider>,
  )
  return onChange
}

describe('ApproverPicker', () => {
  afterEach(() => vi.restoreAllMocks())

  it('narrows the candidates to users who can execute approvals in any scope', async () => {
    renderPicker()

    await userEvent.click(screen.getByRole('combobox'))

    await waitFor(() =>
      expect(usersApi.searchUsers).toHaveBeenCalledWith('', 100, 'approval.execute', undefined, true),
    )
  })

  it('narrows the candidates to the given permission when one is specified', async () => {
    renderPicker(vi.fn(), 'oauth_client.trust')

    await userEvent.click(screen.getByRole('combobox'))

    await waitFor(() =>
      expect(usersApi.searchUsers).toHaveBeenCalledWith('', 100, 'oauth_client.trust', undefined, true),
    )
  })

  it('reports the chosen approver', async () => {
    const onChange = renderPicker()

    await userEvent.click(screen.getByRole('combobox'))
    await userEvent.click(await screen.findByRole('option', { name: '承認者花子(hanako@example.com)' }))

    await waitFor(() => expect(onChange).toHaveBeenCalledWith('approver-1', approver))
  })
})
