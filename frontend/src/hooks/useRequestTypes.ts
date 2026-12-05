import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  createRequestType,
  fetchRequestTypes,
  updateRequestType,
  type CreateRequestTypeInput,
  type UpdateRequestTypeInput,
} from '../api/requestTypes'

export function useRequestTypes(includeInactive = false, enabled = true) {
  return useQuery({
    queryKey: ['request-types', includeInactive],
    queryFn: () => fetchRequestTypes(includeInactive),
    enabled,
  })
}

export function useCreateRequestType() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (input: CreateRequestTypeInput) => createRequestType(input),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['request-types'] })
    },
  })
}

export function useUpdateRequestType() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: ({ id, input }: { id: string; input: UpdateRequestTypeInput }) => updateRequestType(id, input),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['request-types'] })
    },
  })
}
