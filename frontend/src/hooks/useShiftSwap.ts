import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  cancelShiftSwapRequest,
  createShiftSwapRequest,
  createShiftSwapWorkflowRequest,
  fetchMyShiftSwapRequests,
  type CreateShiftSwapRequestInput,
} from '../api/shiftSwap'

const MY_REQUESTS_KEY = ['shift-swap', 'requests', 'mine']

export function useMyShiftSwapRequests() {
  return useQuery({ queryKey: MY_REQUESTS_KEY, queryFn: fetchMyShiftSwapRequests })
}

function useInvalidateShiftSwapRequests() {
  const queryClient = useQueryClient()

  return () => {
    void queryClient.invalidateQueries({ queryKey: MY_REQUESTS_KEY })
  }
}

/** 申請の入口は設定で分かれる: 承認が必要ならワークフローの入口、不要なら直接の申請(設定と違う入口は422)。 */
export function useCreateShiftSwapRequest(approvalRequired: boolean) {
  const invalidate = useInvalidateShiftSwapRequests()

  return useMutation({
    mutationFn: (input: CreateShiftSwapRequestInput) =>
      approvalRequired ? createShiftSwapWorkflowRequest(input) : createShiftSwapRequest(input),
    onSuccess: () => invalidate(),
  })
}

export function useCancelShiftSwapRequest() {
  const invalidate = useInvalidateShiftSwapRequests()

  return useMutation({
    mutationFn: (id: string) => cancelShiftSwapRequest(id),
    onSuccess: () => invalidate(),
  })
}
