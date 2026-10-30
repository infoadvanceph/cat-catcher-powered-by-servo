/* Font Awesome helpers: use a fixed icon allowlist and safe text labels. */
(() => {
  const allowed = new Set(["arrow-left", "arrows-rotate", "bell", "camera", "cat", "check", "check-double", "circle-check", "circle-info", "circle-xmark", "clock-rotate-left", "comment-dots", "crosshairs", "door-open", "download", "envelope", "eye", "eye-slash", "floppy-disk", "gear", "heart", "house", "images", "location-dot", "lock", "magnifying-glass", "microchip", "paper-plane", "paw", "pen-to-square", "phone", "play", "plus", "reply", "right-from-bracket", "right-to-bracket", "rotate", "shield-halved", "stop", "tower-broadcast", "trash-can", "user", "user-check", "user-group", "user-plus", "xmark"]);
  window.fpIcon = (name, style = "solid") => {
    const icon = allowed.has(name) ? name : "user";
    const family = style === "regular" ? "regular" : "solid";
    return `<i class="fa-${family} fa-${icon} fp-icon" aria-hidden="true"></i>`;
  };
  window.fpSetIconLabel = (element, name, label) => {
    if (!element) return;
    element.innerHTML = window.fpIcon(name);
    if (label) element.append(document.createTextNode(` ${label}`));
  };
})();
