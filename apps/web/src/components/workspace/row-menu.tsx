"use client";
// Menu aksi per baris tabel (tombol titik tiga). Posisi fixed agar tidak terpotong
// oleh .ws-table-wrap yang memakai overflow-x.
import { useCallback, useEffect, useId, useRef, useState } from "react";
import Link from "next/link";

export interface RowMenuItem {
  label: string;
  href: string;
  /** Diisi bila aksi tidak tersedia; item tampil nonaktif dengan alasan ini. */
  disabledReason?: string | null;
}

const MENU_WIDTH = 180;

export function RowMenu({ label, items }: { label: string; items: RowMenuItem[] }) {
  const [open, setOpen] = useState(false);
  const [position, setPosition] = useState<{ top: number; left: number } | null>(null);
  const buttonRef = useRef<HTMLButtonElement>(null);
  const menuRef = useRef<HTMLDivElement>(null);
  const menuId = useId();

  const close = useCallback((focusButton = false) => {
    setOpen(false);
    if (focusButton) buttonRef.current?.focus();
  }, []);

  const toggle = () => {
    if (open) { close(); return; }
    const rect = buttonRef.current?.getBoundingClientRect();
    if (rect) {
      const left = Math.max(8, Math.min(rect.right - MENU_WIDTH, window.innerWidth - MENU_WIDTH - 8));
      setPosition({ top: rect.bottom + 6, left });
    }
    setOpen(true);
  };

  useEffect(() => {
    if (!open) return;
    menuRef.current?.querySelector<HTMLElement>("a[href]")?.focus();
    const onPointer = (event: MouseEvent) => {
      const target = event.target as Node;
      if (!menuRef.current?.contains(target) && !buttonRef.current?.contains(target)) close();
    };
    const onKey = (event: KeyboardEvent) => { if (event.key === "Escape") close(true); };
    const onMove = () => close();
    document.addEventListener("mousedown", onPointer);
    document.addEventListener("keydown", onKey);
    window.addEventListener("scroll", onMove, true);
    window.addEventListener("resize", onMove);
    return () => {
      document.removeEventListener("mousedown", onPointer);
      document.removeEventListener("keydown", onKey);
      window.removeEventListener("scroll", onMove, true);
      window.removeEventListener("resize", onMove);
    };
  }, [open, close]);

  return (
    <>
      <button
        ref={buttonRef}
        type="button"
        className="ws-kebab"
        aria-label={label}
        aria-haspopup="menu"
        aria-expanded={open}
        aria-controls={open ? menuId : undefined}
        onClick={toggle}
      >
        <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="currentColor">
          <circle cx="12" cy="5" r="2" /><circle cx="12" cy="12" r="2" /><circle cx="12" cy="19" r="2" />
        </svg>
      </button>
      {open && position && (
        <div
          ref={menuRef}
          id={menuId}
          role="menu"
          aria-label={label}
          className="ws-menu"
          style={{ top: position.top, left: position.left, width: MENU_WIDTH }}
        >
          {items.map(item => item.disabledReason ? (
            <span key={item.label} role="menuitem" aria-disabled="true" className="ws-menu__item ws-menu__item--disabled" title={item.disabledReason}>
              {item.label}
              <span className="ws-menu__hint">{item.disabledReason}</span>
            </span>
          ) : (
            <Link key={item.label} role="menuitem" href={item.href} className="ws-menu__item" onClick={() => close()}>
              {item.label}
            </Link>
          ))}
        </div>
      )}
    </>
  );
}
