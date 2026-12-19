import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { api, ApiError } from '../api';
import type { Client, ClientDetail, PaginatedResponse, WpUser } from '../types';

interface ClientFilters {
  search?: string;
  page?: number;
  per_page?: number;
}

function toQuery(filters: ClientFilters): string {
  const params = new URLSearchParams();
  for (const [k, v] of Object.entries(filters)) {
    if (v !== undefined && v !== '' && v !== 0) {
      params.set(k, String(v));
    }
  }
  return params.toString();
}

export function useClients(filters: ClientFilters = {}) {
  return useQuery({
    queryKey: ['clients', filters],
    queryFn: () => api.get<PaginatedResponse<Client>>(`clients?${toQuery(filters)}`),
  });
}

export function useClient(id: number | undefined) {
  return useQuery({
    queryKey: ['client', id],
    queryFn: () => api.get<ClientDetail>(`clients/${id}`),
    enabled: id !== undefined && id > 0,
    retry: (failureCount, error) => !(error instanceof ApiError && error.status === 404) && failureCount < 1,
  });
}

export function useCreateClient() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: (data: Record<string, unknown>) =>
      api.post<{ id: number }>('clients', data),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['clients'] });
    },
  });
}

export function useUpdateClient() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: ({ id, ...data }: { id: number } & Record<string, unknown>) =>
      api.put<{ id: number; updated: boolean }>(`clients/${id}`, data),
    onSuccess: (_data, variables) => {
      qc.invalidateQueries({ queryKey: ['clients'] });
      qc.invalidateQueries({ queryKey: ['client', variables.id] });
    },
  });
}

export function useDeleteClient() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: (id: number) => api.del<{ deleted: boolean }>(`clients/${id}`),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['clients'] });
    },
  });
}

export function useWpUsers(search: string) {
  return useQuery({
    queryKey: ['ps-wp-users', search],
    queryFn: () => api.get<{ items: WpUser[] }>(`wp-users?search=${encodeURIComponent(search)}`),
    enabled: search.length >= 2,
  });
}
