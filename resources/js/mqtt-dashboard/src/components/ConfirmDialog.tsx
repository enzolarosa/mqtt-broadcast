import { useEffect, useRef, type ReactNode } from 'react';

interface ConfirmDialogProps {
  title: string;
  children: ReactNode;
  action: string;
  danger?: boolean;
  onConfirm: () => void;
  onClose: () => void;
}

export function ConfirmDialog({ title, children, action, danger, onConfirm, onClose }: ConfirmDialogProps) {
  const ref = useRef<HTMLDialogElement>(null);

  useEffect(() => {
    ref.current?.showModal();
  }, []);

  return (
    <dialog
      ref={ref}
      onClose={onClose}
      aria-labelledby="confirm-title"
      className="m-auto w-[min(32rem,calc(100vw-2rem))] rounded border border-control bg-ground p-6 text-ink backdrop:bg-black/50"
    >
      <h2 id="confirm-title" className="text-xl font-bold leading-tight">{title}</h2>
      <div className="mt-2">{children}</div>
      <form method="dialog" className="mt-6 flex flex-wrap justify-end gap-3">
        <button className="button" autoFocus>Cancel</button>
        <button className={`button ${danger ? 'button-danger' : 'button-primary'}`} onClick={onConfirm}>{action}</button>
      </form>
    </dialog>
  );
}
