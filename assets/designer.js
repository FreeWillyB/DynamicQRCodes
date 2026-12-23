/* Dynamic QR Codes: browser-only design, preview, PNG and SVG export. */
(function (root) {
  "use strict";
  const HEX = /^#[0-9a-f]{6}$/i;
  const SLUG = /^[a-z0-9][a-z0-9-]{0,79}$/;
  const QUIET = 4;
  const luminance = hex => {
    const v = [1, 3, 5].map(i => parseInt(hex.slice(i, i + 2), 16) / 255)
      .map(x => x <= .04045 ? x / 12.92 : Math.pow((x + .055) / 1.055, 2.4));
    return .2126 * v[0] + .7152 * v[1] + .0722 * v[2];
  };
  function contrast(fg, bg) {
    if (!HEX.test(fg) || !HEX.test(bg)) return 0;
    return (luminance(bg) + .05) / (luminance(fg) + .05);
  }
  // Exact centering on an odd-width matrix, with offsets snapped to whole modules.
  // Size controls the bounded square (including padding) as an approximate percent
  // of matrix width. The QR version can adapt to keep the image centered.
  const DEFAULT_LAYOUT = {size: 18, x: 0, y: 0};
  function validLayout(layout) {
    return layout && Number.isInteger(layout.size) && layout.size >= 8 && layout.size <= 22 &&
      Number.isInteger(layout.x) && layout.x >= -25 && layout.x <= 25 &&
      Number.isInteger(layout.y) && layout.y >= -25 && layout.y <= 25;
  }
  function logoBox(matrix, layout = DEFAULT_LAYOUT) {
    if (!validLayout(layout)) throw new Error("Invalid logo size or position.");
    const n = matrix.size, center = (n - 1) / 2;
    // Select the nearest odd module width, so an unshifted logo is exactly centered.
    const side = Math.max(3, 2 * Math.round((n * layout.size / 100 - 1) / 2) + 1);
    const x = Math.round(center + n * layout.x / 100) - (side - 1) / 2;
    const y = Math.round(center + n * layout.y / 100) - (side - 1) / 2;
    if (x < 0 || y < 0 || x + side > n || y + side > n) return null;
    return {x, y, side};
  }
  function logoArea(matrix, layout = DEFAULT_LAYOUT) {
    const box = logoBox(matrix, layout);
    if (!box) return null;
    const {x, y, side} = box;
    for (let j = y; j < y + side; j++) {
      for (let i = x; i < x + side; i++) if (matrix.fixed[j][i]) return null;
    }
    return {x, y, side};
  }
  function findSafePlacement(matrix, layout = DEFAULT_LAYOUT) {
    if (!validLayout(layout)) throw new Error("Invalid logo size or position.");
    if (logoArea(matrix, layout)) return {...layout};
    let best = null, distance = Infinity;
    // Search nearest to the requested spot, preserving the requested size.
    for (let y = -25; y <= 25; y++) {
      for (let x = -25; x <= 25; x++) {
        const d = (x - layout.x) ** 2 + (y - layout.y) ** 2;
        if (d >= distance) continue;
        const candidate = {size: layout.size, x, y};
        if (logoArea(matrix, candidate)) { best = candidate; distance = d; }
      }
    }
    return best;
  }
  const structuralCache = new Map();
  function structure(version) {
    if (!structuralCache.has(version)) structuralCache.set(version, root.KQRStructure(version));
    return structuralCache.get(version);
  }
  function fixedFraction(matrix, area) {
    let fixed = 0;
    for (let y = area.y; y < area.y + area.side; y++) {
      for (let x = area.x; x < area.x + area.side; x++) if (matrix.fixed[y][x]) fixed++;
    }
    return fixed / (area.side * area.side);
  }
  // QR versions are standard ISO/IEC 18004 matrix sizes, not altered data or
  // alignment layouts. Choose a clear center without moving the requested logo.
  function selectLogoMatrix(value, base, layout = DEFAULT_LAYOUT, mode = "auto", encodeVersion = v => root.KQRMatrix(value, v)) {
    if (!validLayout(layout)) throw new Error("Invalid logo size or position.");
    if (!["auto", "compact"].includes(mode)) throw new Error("Invalid logo rendering mode.");
    const centered = layout.x === 0 && layout.y === 0;
    const baseArea = logoArea(base, layout);
    if (baseArea) return {matrix:base, layout:{...layout}, integrated:false, expanded:false, fitted:false};
    // Custom offsets retain the strict functional-module protection.
    if (!centered) return null;
    const box = logoBox(base, layout);
    // Do not let a central alignment pattern swallow a tiny logo entirely.
    if (mode === "compact" && box && fixedFraction(base, box) <= .35) {
      return {matrix:base, layout:{...layout}, integrated:true, expanded:false, fitted:false};
    }
    const min = base.version || (base.size - 17) / 4;
    function fit(request) {
      for (let v = min; v <= 40; v++) {
        const mask = v === min ? base : structure(v);
        if (!logoArea(mask, request)) continue;
        const matrix = v === min ? base : encodeVersion(v);
        return {matrix, layout:{...request}, integrated:false, expanded:v > min, fitted:request.size !== layout.size};
      }
      return null;
    }
    // First preserve the requested size, then try a smaller fully visible logo
    // if no standard matrix version has sufficient clear central space.
    const full = fit(layout);
    if (full) return full;
    for (let size = layout.size - 1; size >= 8; size--) {
      const smaller = fit({...layout,size});
      if (smaller) return smaller;
    }
    // Dense matrices can have unavoidable central functional patterns.
    // Integrate these patterns on top of a geometrically centered image instead
    // of suppressing the image or moving it. All light and dark fixed cells
    // are repainted exactly as in the original encoded matrix.
    if (box) return {matrix:base, layout:{...layout}, integrated:true, expanded:false, fitted:false};
    throw new Error("Could not determine a centered logo area.");
  }
  function renderSvg(matrix, options) {
    const {fg, bg, style, logo, layout = DEFAULT_LAYOUT, integrated = false} = options;
    if (contrast(fg, bg) < 4.5) throw new Error("Use a dark foreground and light background with at least 4.5:1 contrast.");
    if (!["square", "rounded", "dots"].includes(style)) throw new Error("Invalid module style.");
    const n = matrix.size, w = n + QUIET * 2;
    let area = null;
    if (logo) {
      if (!/^data:image\/png;base64,[A-Za-z0-9+/=]+$/.test(logo.data) || !Number.isFinite(logo.width) ||
          !Number.isFinite(logo.height) || logo.width <= 0 || logo.height <= 0) throw new Error("Invalid logo.");
      if (integrated && (layout.x !== 0 || layout.y !== 0)) throw new Error("Integrated rendering requires a centered logo.");
      area = integrated ? logoBox(matrix, layout) : logoArea(matrix, layout);
      if (!area) throw new Error("Logo overlaps an essential QR pattern. Center it, move it, reduce its size, or choose Find safe position.");
    }
    let shapes = "", path = "";
    for (let y = 0; y < n; y++) {
      for (let x = 0; x < n; x++) {
        if (!matrix.modules[y][x]) continue;
        if (area && x >= area.x && x < area.x + area.side && y >= area.y && y < area.y + area.side) continue;
        const a = x + QUIET, b = y + QUIET;
        if (style === "square" || matrix.fixed[y][x]) {
          path += `M${a} ${b}h1v1h-1z`;
        } else if (style === "rounded") {
          shapes += `<rect x="${a}" y="${b}" width="1" height="1" rx=".22"/>`;
        } else {
          shapes += `<circle cx="${a + .5}" cy="${b + .5}" r=".46"/>`;
        }
      }
    }
    let svg = `<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 ${w} ${w}" width="1024" height="1024"><rect width="${w}" height="${w}" fill="${bg}"/><g fill="${fg}"><path shape-rendering="crispEdges" d="${path}"/>${shapes}</g>`;
    if (area) {
      const pad = .55, inner = area.side - pad * 2;
      const factor = Math.min(inner / logo.width, inner / logo.height);
      const iw = logo.width * factor, ih = logo.height * factor;
      const x = area.x + QUIET, y = area.y + QUIET;
      svg += `<rect x="${x}" y="${y}" width="${area.side}" height="${area.side}" fill="${bg}"/><image x="${x + (area.side - iw) / 2}" y="${y + (area.side - ih) / 2}" width="${iw}" height="${ih}" xlink:href="${logo.data}"/>`;
      if (integrated) {
        let light = "", dark = "";
        for (let row = area.y; row < area.y + area.side; row++) {
          for (let col = area.x; col < area.x + area.side; col++) {
            if (!matrix.fixed[row][col]) continue;
            const cell = `M${col+QUIET} ${row+QUIET}h1v1h-1z`;
            if (matrix.modules[row][col]) dark += cell; else light += cell;
          }
        }
        svg += `<g shape-rendering="crispEdges"><path fill="${bg}" d="${light}"/><path fill="${fg}" d="${dark}"/></g>`;
      }
    }
    return {svg: svg + "</svg>", width: w, area, integrated};
  }
  const api = {contrast, logoBox, logoArea, findSafePlacement, selectLogoMatrix, renderSvg};
  if (typeof module !== "undefined" && module.exports) module.exports = api;
  root.KQRDesigner = api;
  if (typeof document === "undefined") return;

  const $ = id => document.getElementById(id);
  const deleteForm = $("kqr-delete-form");
  if (deleteForm) deleteForm.addEventListener("submit", event => {
    if (!root.confirm("Permanently delete this QR link and its analytics? Previously printed codes will stop working.")) event.preventDefault();
  });
  const override = $("kqr-global-override"), globalExpired = $("kqr-global-expired");
  if (override && globalExpired) {
    const requireGlobal = () => { globalExpired.required = override.checked; };
    override.addEventListener("change", requireGlobal);
    requireGlobal();
  }
  const form = $("kqr-form");
  if (!form) return;
  const preview = $("kqr-preview"), message = $("kqr-message"), png = $("kqr-png"), svgButton = $("kqr-svg");
  const slug = $("kqr-slug"), fg = $("kqr-fg"), bg = $("kqr-bg"), style = $("kqr-style"), logoId = $("kqr-logo");
  const logoSize = $("kqr-logo-size"), logoX = $("kqr-logo-x"), logoY = $("kqr-logo-y"), logoMode = $("kqr-logo-mode");
  function logoLayout() {
    return {size: Number(logoSize.value), x: Number(logoX.value), y: Number(logoY.value)};
  }
  const saved = Number($("kqr-saved-id").value) > 0;
  const cfg = root.KQR_CONFIG;
  let logoCache = null, renderVersion = 0, current = null, previewObject = null, updateTimer;
  let matrixCache = null;
  function url() { return cfg.urlTemplate.replace("KQRPLACEHOLDER", slug.value); }
  function getMatrix() {
    const value = url();
    if (!matrixCache || matrixCache.value !== value) {
      const matrix = root.KQRMatrix(value);
      matrixCache = {value, matrix, versions:new Map([[matrix.version,matrix]])};
    }
    return matrixCache.matrix;
  }
  function getVersionMatrix(version) {
    getMatrix();
    if (!matrixCache.versions.has(version)) matrixCache.versions.set(version, root.KQRMatrix(matrixCache.value, version));
    return matrixCache.versions.get(version);
  }
  function formatOffset(value) { return (value > 0 ? "+" : "") + value + "%"; }
  function updateLogoLabels() {
    $("kqr-logo-size-value").textContent = logoSize.value + "%";
    $("kqr-logo-x-value").textContent = formatOffset(Number(logoX.value));
    $("kqr-logo-y-value").textContent = formatOffset(Number(logoY.value));
    $("kqr-logo-safe").disabled = !Number(logoId.value) || !SLUG.test(slug.value);
  }
  function showPreview(result, value) {
    if (previewObject) URL.revokeObjectURL(previewObject);
    previewObject = URL.createObjectURL(new Blob([result.svg], {type: "image/svg+xml"}));
    const img = document.createElement("img");
    img.alt = "QR code for " + value;
    img.src = previewObject;
    preview.replaceChildren(img);
  }
  function setMessage(text, error = false) {
    message.textContent = text;
    message.classList.toggle("kqr-error", error);
  }
  function setEnabled(on) { png.disabled = svgButton.disabled = !on; }
  function clearPreview(text) {
    if (previewObject) URL.revokeObjectURL(previewObject);
    previewObject = null;
    preview.textContent = text;
  }
  async function localLogo(id) {
    if (!id || id === "0") return null;
    if (logoCache && logoCache.id === id) return logoCache.promise;
    const promise = (async () => {
      const u = new URL(cfg.ajaxUrl);
      u.searchParams.set("action", "kqr_logo");
      u.searchParams.set("id", id);
      u.searchParams.set("_ajax_nonce", cfg.logoNonce);
      const response = await fetch(u, {credentials: "same-origin", cache: "no-store"});
      if (!response.ok || !/^image\/(png|jpeg|webp)$/.test(response.headers.get("content-type") || "")) throw new Error("Logo unavailable. Choose another image or remove it.");
      const blob = await response.blob();
      const object = URL.createObjectURL(blob);
      try {
        const image = await loadImage(object);
        const scale = Math.min(1, 512 / Math.max(image.naturalWidth, image.naturalHeight));
        const canvas = document.createElement("canvas");
        canvas.width = Math.max(1, Math.round(image.naturalWidth * scale));
        canvas.height = Math.max(1, Math.round(image.naturalHeight * scale));
        canvas.getContext("2d").drawImage(image, 0, 0, canvas.width, canvas.height);
        return {data: canvas.toDataURL("image/png"), width: canvas.width, height: canvas.height};
      } finally { URL.revokeObjectURL(object); }
    })();
    logoCache = {id, promise};
    return promise;
  }
  function loadImage(source) {
    return new Promise((resolve, reject) => {
      const image = new Image();
      image.onload = () => resolve(image);
      image.onerror = () => reject(new Error("Unable to render this image."));
      image.src = source;
    });
  }
  async function refresh() {
    const version = ++renderVersion;
    current = null;
    setEnabled(false);
    $("kqr-fg-hex").textContent = fg.value.toUpperCase();
    $("kqr-bg-hex").textContent = bg.value.toUpperCase();
    $("kqr-logo-label").textContent = Number(logoId.value) ? "Logo selected" : "No logo";
    $("kqr-remove-logo").disabled = !Number(logoId.value);
    updateLogoLabels();
    $("kqr-copy").disabled = !SLUG.test(slug.value);
    $("kqr-short-url").textContent = SLUG.test(slug.value) ? url() : "Enter a valid slug";
    if (!SLUG.test(slug.value)) { clearPreview("Enter a valid slug to preview."); setMessage("Use letters, digits and hyphens."); return; }
    if (contrast(fg.value, bg.value) < 4.5) { clearPreview("Increase color contrast."); setMessage("Use a dark foreground and a light background (minimum 4.5:1 contrast).", true); return; }
    setMessage("Generating preview…");
    try {
      const value = url();
      const base = getMatrix();
      const logo = await localLogo(logoId.value);
      if (version !== renderVersion) return;
      const layout = logoLayout();
      const design = logo ? selectLogoMatrix(value, base, layout, logoMode.value, getVersionMatrix) :
        {matrix:base, layout, integrated:false, expanded:false, fitted:false};
      // Only custom offsets can be blocked: centered logos always use an
      // alternate standard version or integrated functional patterns.
      if (!design) {
        showPreview(renderSvg(base, {fg: fg.value, bg: bg.value, style: style.value}), value);
        setMessage("Custom logo overlaps an essential QR pattern. Center the logo or choose Find safe position. Downloads are disabled.", true);
        return;
      }
      const matrix = design.matrix;
      const result = renderSvg(matrix, {fg: fg.value, bg: bg.value, style: style.value, logo, layout:design.layout, integrated:design.integrated});
      result.slug = slug.value;
      result.bg = bg.value;
      current = result;
      showPreview(result, value);
      let note = "High error correction · " + matrix.size + " × " + matrix.size + " modules";
      if (result.area) {
        note += layout.x === 0 && layout.y === 0 ? " · Logo centered" : " · Custom logo position";
        if (design.expanded) note += " · Standard QR version expanded for clear center";
        if (design.fitted) note += " · Logo fitted to " + design.layout.size + "% to preserve patterns";
        if (design.integrated) note += " · QR patterns integrated into logo";
      }
      setMessage(note);
      setEnabled(saved);
    } catch (err) {
      if (version !== renderVersion) return;
      clearPreview("Preview unavailable.");
      setMessage(err instanceof Error ? err.message : "Unable to generate QR code.", true);
    }
  }
  function queue() {
    clearTimeout(updateTimer);
    updateLogoLabels();
    ++renderVersion;
    current = null;
    setEnabled(false);
    updateTimer = setTimeout(refresh, 120);
  }
  for (const input of [slug, fg, bg, style, logoId, logoSize, logoX, logoY, logoMode]) {
    input.addEventListener("input", queue);
    input.addEventListener("change", queue);
  }
  $("kqr-logo-center").addEventListener("click", () => {
    logoX.value = logoY.value = "0";
    queue();
  });
  $("kqr-logo-reset").addEventListener("click", () => {
    logoSize.value = "18";
    logoX.value = logoY.value = "0";
    logoMode.value = "auto";
    queue();
  });
  $("kqr-logo-safe").addEventListener("click", () => {
    if (!SLUG.test(slug.value) || !Number(logoId.value)) return;
    try {
      const layout = logoLayout();
      if (layout.x === 0 && layout.y === 0) {
        logoMode.value = "auto";
        queue();
        return;
      }
      const matrix = getMatrix();
      const safe = findSafePlacement(matrix, layout);
      if (!safe) { setMessage("No clear custom position at this size. Center the logo or reduce the size.", true); return; }
      logoX.value = String(safe.x);
      logoY.value = String(safe.y);
      queue();
    } catch (err) { setMessage(err.message || "Unable to find safe placement.", true); }
  });
  document.querySelectorAll(".kqr-palettes button").forEach(button => button.addEventListener("click", () => {
    fg.value = button.dataset.fg;
    bg.value = button.dataset.bg;
    queue();
  }));
  $("kqr-pick-logo").addEventListener("click", () => {
    if (!root.wp || !wp.media) { setMessage("WordPress Media Library is unavailable.", true); return; }
    const frame = wp.media({title: "Choose your QR logo", button: {text: "Use logo"}, library: {type: "image"}, multiple: false});
    frame.on("select", () => {
      const item = frame.state().get("selection").first().toJSON();
      if (!["image/png", "image/jpeg", "image/webp"].includes(item.mime)) {
        setMessage("Please choose a PNG, JPEG or WebP image.", true);
        return;
      }
      logoId.value = String(item.id);
      logoCache = null;
      queue();
    });
    frame.open();
  });
  $("kqr-remove-logo").addEventListener("click", () => {
    logoId.value = "0";
    logoCache = null;
    queue();
  });
  $("kqr-copy").addEventListener("click", async () => {
    if (!SLUG.test(slug.value)) return;
    try {
      await navigator.clipboard.writeText(url());
      const button = $("kqr-copy");
      button.textContent = "Copied!";
      setTimeout(() => { button.textContent = "Copy"; }, 1300);
    } catch (_) {
      const range = document.createRange();
      range.selectNodeContents($("kqr-short-url"));
      const selection = root.getSelection();
      selection.removeAllRanges(); selection.addRange(range);
      setMessage("URL selected. Copy it with your browser or keyboard.");
    }
  });
  form.addEventListener("submit", event => {
    if (contrast(fg.value, bg.value) < 4.5) {
      event.preventDefault(); setMessage("Correct the color contrast before saving.", true); fg.focus();
    }
    // Redirect settings remain independently editable even if a logo needs
    // repositioning. Unsafe layouts can never be exported from the designer.
  });
  function download(blob, filename) {
    const object = URL.createObjectURL(blob), a = document.createElement("a");
    a.href = object; a.download = filename;
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(object), 2000);
  }
  svgButton.addEventListener("click", () => {
    if (!saved || !current) return;
    download(new Blob([current.svg], {type: "image/svg+xml"}), current.slug + ".svg");
  });
  png.addEventListener("click", async () => {
    if (!saved || !current) return;
    const result = current;
    const size = Number($("kqr-size").value);
    if (![512,1024,2048].includes(size)) return;
    const availableScale = Math.floor(size / result.width);
    const scale = availableScale >= 2 ? availableScale - availableScale % 2 : availableScale;
    const dim = scale * result.width;
    if (scale < 1) { setMessage("Increase PNG resolution.", true); return; }
    const sizedSvg = result.svg.replace('width="1024" height="1024"', `width="${dim}" height="${dim}"`);
    const object = URL.createObjectURL(new Blob([sizedSvg], {type: "image/svg+xml"}));
    try {
      const image = await loadImage(object), canvas = document.createElement("canvas");
      canvas.width = canvas.height = size;
      const ctx = canvas.getContext("2d");
      ctx.fillStyle = result.bg;
      ctx.fillRect(0, 0, size, size);
      // Keep modules aligned to whole pixels. Additional padding preserves the quiet zone.
      const start = Math.floor((size - dim) / 2);
      ctx.drawImage(image, start, start, dim, dim);
      const blob = await new Promise(resolve => canvas.toBlob(resolve, "image/png"));
      if (!blob) throw new Error("PNG export failed.");
      download(blob, result.slug + "-" + size + ".png");
    } catch (err) { setMessage(err.message || "PNG export failed.", true); }
    finally { URL.revokeObjectURL(object); }
  });
  refresh();
})(typeof window !== "undefined" ? window : globalThis);
