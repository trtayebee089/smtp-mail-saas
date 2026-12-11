export type ToastTone = 'ok' | 'bad' | 'info';
export type ToastItem = { id: number; tone: ToastTone; text: string };

export const useToasts = () => useState<ToastItem[]>('toasts', () => []);

/** Returns push(tone, text); toasts disappear after 4 s (7 s for errors). */
export function useToast() {
  const items = useToasts();
  return (tone: ToastTone, text: string) => {
    const id = Date.now() + Math.random();
    items.value = [...items.value, { id, tone, text }];
    setTimeout(() => { items.value = items.value.filter((t) => t.id !== id); }, tone === 'bad' ? 7000 : 4000);
  };
}
