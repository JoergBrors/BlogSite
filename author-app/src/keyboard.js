// Bildschirmtastatur: Höhe, die die Tastatur vom Layout-Viewport verdeckt (über die Visual-Viewport-API).
// Browser mit „resizes-content“ verkleinern den Layout-Viewport selbst; dann ist der Wert 0 und nichts ist zu tun.
export const KEYBOARD_MIN = 120; // darunter: Adressleiste o. Ä., keine Tastatur

export function keyboardInset(layoutHeight, vv) {
  if (!vv || !Number.isFinite(vv.height)) return 0;
  const top = Number.isFinite(vv.offsetTop) ? vv.offsetTop : 0;
  return Math.max(0, Math.round(layoutHeight - vv.height - top));
}
export const keyboardOpen = (inset) => inset >= KEYBOARD_MIN;
