/* FinderPaws webcam capture and protected admin gallery. */
function selectCaptureCat(predictions, threshold) {
  return predictions.filter(item => item.class === "cat" && Number.isFinite(item.score)
    && item.score >= threshold && item.score <= 1)
    .sort((a, b) => b.score - a.score)[0] || null;
}

function createCatCaptureGate() {
  let consecutive = 0;
  let lastAttempt = -Infinity;
  return {
    observe(predictions, threshold, now, cooldownMs) {
      const cat = selectCaptureCat(predictions, threshold);
      consecutive = cat ? consecutive + 1 : 0;
      return { cat, consecutive, ready: !!cat && consecutive >= 1 && now - lastAttempt >= cooldownMs };
    },
    attempted(now) { lastAttempt = now; consecutive = 0; },
    reset() { consecutive = 0; }
  };
}

function loadCaptureScript(src, available) {
  if (available()) return Promise.resolve();
  return new Promise((resolve, reject) => {
    const script = document.createElement("script");
    const timeout = setTimeout(() => finish(new Error("Model download timed out. Check your internet connection and try again.")), 45000);
    const finish = error => {
      clearTimeout(timeout);
      script.onload = script.onerror = null;
      if (error) { script.remove(); reject(error); } else resolve();
    };
    script.src = src;
    script.onload = () => finish(available() ? null : new Error("The cat detection library could not start."));
    script.onerror = () => finish(new Error("Cannot download the cat detection model. Check your internet connection."));
    document.head.append(script);
  });
}

async function initializeCameraMonitoring() {
  const el = id => document.getElementById(id);
  const video = el("laptopCameraVideo");
  const start = el("startLaptopCameraBtn");
  const stop = el("stopLaptopCameraBtn");
  const manual = el("captureLaptopCameraBtn");
  const automatic = el("automaticCatCaptureBtn");
  const cameraSelect = el("webcamDeviceSelect");
  const thresholdInput = el("catConfidenceThreshold");
  const cooldownInput = el("catCaptureCooldown");
  const captureStatus = el("captureSaveStatus");
  const autoStatus = el("automaticCaptureStatus");
  const retry = el("retryCaptureSaveBtn");
  const discard = el("discardCaptureBtn");
  const gallery = el("captureGallery");
  const galleryStatus = el("captureGalleryStatus");
  const refresh = el("refreshCaptureGalleryBtn");
  const previous = el("captureGalleryPreviousBtn");
  const next = el("captureGalleryNextBtn");
  const sourceFilter = el("captureSourceFilter");
  const dayFilter = el("captureDayFilter");
  const dialog = el("captureImageDialog");
  let authorized = false;
  let cameraPending = false;
  let cameraGeneration = 0;
  let automaticEnabled = false;
  let automaticGeneration = 0;
  let automaticTimer = null;
  let inferenceBusy = false;
  let model = null;
  let modelPromise = null;
  let saving = false;
  let pendingCapture = null;
  let latestSavedImage = "";
  let latestSavedCaptureId = null;
  let viewerRecord = null;
  const deletingIds = new Set();
  const galleryDialog = el("captureGalleryDialog");
  let galleryOffset = 0;
  let galleryHasMore = false;
  let galleryController = null;
  let galleryVersion = 0;
  let galleryUrls = [];
  let viewerUrl = null;
  let viewerGeneration = 0;
  const gate = createCatCaptureGate();
  const inferenceCanvas = document.createElement("canvas");

  function message(element, text, error = false) {
    element.textContent = text;
    element.classList.toggle("capture-error", error);
  }

  function sessionToken() {
    try { return JSON.parse(localStorage.getItem("finderPawsExistingSession") || "null")?.token || ""; }
    catch { return ""; }
  }

  async function request(action, { payload, parameters = {}, image = false, signal, method } = {}) {
    const query = new URLSearchParams({ action, ...parameters });
    const controller = new AbortController();
    const abort = () => controller.abort();
    if (signal?.aborted) controller.abort();
    signal?.addEventListener("abort", abort, { once: true });
    const timeout = setTimeout(abort, 30000);
    try {
      const response = await fetch(`../backend/php.index.php?${query}`, {
        method: method || (payload ? "POST" : "GET"),
        headers: { Authorization: `Bearer ${sessionToken()}`, ...(payload ? { "Content-Type": "application/json" } : {}) },
        body: payload ? JSON.stringify(payload) : undefined,
        cache: "no-store", signal: controller.signal
      });
      if (!response.ok) {
        const detail = await response.json().catch(() => ({}));
        if (response.status === 401) {
          localStorage.removeItem("finderPawsExistingSession");
          stopCamera();
          window.location.replace("../frontend/login.html");
        } else if (response.status === 403) {
          stopCamera();
          window.location.replace("../frontend/dashboard.html");
        }
        throw new Error(detail.error || `Server request failed (${response.status}).`);
      }
      return image ? response.blob() : response.json();
    } catch (error) {
      if (error.name === "AbortError" && !signal?.aborted) throw new Error("Server request timed out. Your capture has not been confirmed saved.");
      throw error;
    } finally {
      clearTimeout(timeout);
      signal?.removeEventListener("abort", abort);
    }
  }

  function controls() {
    const live = !!laptopCameraStream;
    start.disabled = !authorized || live || cameraPending;
    stop.disabled = !live && !cameraPending;
    manual.disabled = !authorized || !live || saving || !!pendingCapture;
    automatic.disabled = !authorized || !live || !!pendingCapture;
    fpSetIconLabel(automatic, automaticEnabled ? "stop" : "cat", automaticEnabled ? "Stop Automatic Capture" : "Enable Cat Auto Capture");
    automatic.setAttribute("aria-pressed", String(automaticEnabled));
    cameraSelect.disabled = live || cameraPending;
    thresholdInput.disabled = cooldownInput.disabled = automaticEnabled;
    retry.hidden = discard.hidden = !pendingCapture;
    retry.disabled = discard.disabled = saving;
  }

  function resetDetection() {
    monitoringData.detection = { catDetected: null, confidence: null, detectedAt: null };
    renderCameraDetection();
  }

  function stopAutomatic(text = "Automatic capture is off.", error = false) {
    automaticEnabled = false;
    automaticGeneration++;
    clearTimeout(automaticTimer);
    gate.reset();
    message(autoStatus, text, error);
    resetDetection();
    controls();
  }

  function stopCamera() {
    cameraGeneration++;
    cameraPending = false;
    stopAutomatic();
    if (laptopCameraStream) laptopCameraStream.getTracks().forEach(track => track.stop());
    laptopCameraStream = null;
    video.pause();
    video.srcObject = null;
    video.hidden = true;
    monitoringData.camera.connected = false;
    renderHardwareStatus();
    renderCameraDetection();
    controls();
  }

  async function refreshCameras() {
    if (!navigator.mediaDevices?.enumerateDevices) return;
    const selected = laptopCameraStream?.getVideoTracks()[0]?.getSettings()?.deviceId || cameraSelect.value;
    try {
      const cameras = (await navigator.mediaDevices.enumerateDevices()).filter(device => device.kind === "videoinput");
      cameraSelect.replaceChildren(new Option("Default camera", ""));
      cameras.forEach((device, index) => cameraSelect.add(new Option(device.label || `Webcam ${index + 1}`, device.deviceId)));
      if (Array.from(cameraSelect.options).some(option => option.value === selected)) cameraSelect.value = selected;
    } catch { /* Default camera still works if device enumeration is blocked. */ }
  }

  function drawFrame(canvas, maximumWidth) {
    if (!laptopCameraStream || !video.videoWidth || !video.videoHeight || video.readyState < 2) {
      throw new Error("Camera is still loading or disconnected. Start the webcam and try again.");
    }
    const ratio = Math.min(1, maximumWidth / video.videoWidth, 1600 / video.videoHeight);
    canvas.width = Math.round(video.videoWidth * ratio);
    canvas.height = Math.round(video.videoHeight * ratio);
    const context = canvas.getContext("2d");
    if (!context) throw new Error("Camera frame cannot be read in this browser.");
    context.drawImage(video, 0, 0, canvas.width, canvas.height);
    return new Date().toISOString();
  }

  function captureId() {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    return Array.from(bytes, byte => byte.toString(16).padStart(2, "0")).join("");
  }

  async function savePendingCapture() {
    if (!pendingCapture || saving) return;
    const current = pendingCapture;
    saving = true;
    controls();
    message(captureStatus, "Saving picture to the capture gallery…");
    try {
      const result = await request("capture_save", { payload: current });
      latestSavedImage = current.image;
      latestSavedCaptureId = result.capture.id;
      monitoringData.camera.latestImage = latestSavedImage;
      monitoringData.camera.lastCapture = result.capture.capturedAt;
      pendingCapture = null;
      renderCameraDetection();
      renderHardwareStatus();
      message(captureStatus, `${current.source === "automatic" ? "Cat auto capture" : "Manual capture"} saved — ${formatDateTime(result.capture.savedAt)}.`);
      addMonitoringEvent(current.source === "automatic" ? "Cat Photo Saved" : "Manual Photo Saved",
        "A webcam picture was saved to the admin capture gallery.", "success", "camera-photo-saved");
      // Gallery errors must not turn a successful save into an unsaved capture.
      loadGallery(galleryOffset);
    } catch (error) {
      stopAutomatic("Automatic capture stopped because the picture could not be saved. Retry or discard the pending picture.", true);
      message(captureStatus, `Not confirmed saved: ${error.message} Use Retry Save.`, true);
    } finally {
      saving = false;
      controls();
    }
  }

  async function captureFrame(canvas, source, capturedAt, cat = null) {
    if (saving || pendingCapture) return;
    pendingCapture = {
      id: captureId(), image: canvas.toDataURL("image/jpeg", 0.88),
      source, capturedAt, trapId: monitoringData.trapId,
      ...(source === "automatic" ? { detectedClass: "cat", confidence: cat.score,
        threshold: Number(thresholdInput.value) / 100, model: "coco-ssd-2.2.2" } : {})
    };
    await savePendingCapture();
  }

  async function ensureModel() {
    if (model) return model;
    if (!modelPromise) {
      modelPromise = (async () => {
        await loadCaptureScript("https://cdn.jsdelivr.net/npm/@tensorflow/tfjs@4.22.0/dist/tf.min.js", () => !!window.tf);
        await loadCaptureScript("https://cdn.jsdelivr.net/npm/@tensorflow-models/coco-ssd@2.2.2/dist/coco-ssd.min.js", () => !!window.cocoSsd);
        await window.tf.ready();
        model = await window.cocoSsd.load({ base: "mobilenet_v2" });
        return model;
      })().catch(error => { modelPromise = null; throw error; });
    }
    return modelPromise;
  }

  function scheduleDetection(generation) {
    if (automaticEnabled && generation === automaticGeneration && !document.hidden) {
      clearTimeout(automaticTimer);
      automaticTimer = setTimeout(() => detectCatFrame(generation), 500);
    }
  }

  async function detectCatFrame(generation) {
    if (!automaticEnabled || generation !== automaticGeneration || !laptopCameraStream || document.hidden) return;
    if (inferenceBusy || saving || pendingCapture) { scheduleDetection(generation); return; }
    inferenceBusy = true;
    try {
      const capturedAt = drawFrame(inferenceCanvas, 960);
      // Detect and upload this SAME frozen frame, rather than a later video frame.
      const predictions = await model.detect(inferenceCanvas, 20, 0.5);
      if (!automaticEnabled || generation !== automaticGeneration || !laptopCameraStream || document.hidden) return;
      const result = gate.observe(predictions, Number(thresholdInput.value) / 100, Date.now(), Number(cooldownInput.value) * 1000);
      monitoringData.detection = { catDetected: !!result.cat, confidence: result.cat?.score ?? null, detectedAt: capturedAt };
      renderCameraDetection();
      if (!result.cat) message(autoStatus, "Scanning webcam — no qualifying cat detected. No automatic picture saved.");
      else if (result.consecutive < 2) message(autoStatus, "Cat candidate detected. Waiting for another matching frame…");
      else message(autoStatus, `Cat detected (${Math.round(result.cat.score * 100)}%). Capture cooldown: ${cooldownInput.value} seconds.`);
      if (result.ready) {
        gate.attempted(Date.now());
        await captureFrame(inferenceCanvas, "automatic", capturedAt, result.cat);
      }
    } catch (error) {
      if (generation === automaticGeneration) stopAutomatic(`Cat detection stopped: ${error.message}`, true);
    } finally {
      inferenceBusy = false;
      scheduleDetection(generation);
    }
  }

  async function startAutomatic() {
    const threshold = Number(thresholdInput.value);
    const cooldown = Number(cooldownInput.value);
    if (!Number.isFinite(threshold) || threshold < 50 || threshold > 75
      || !Number.isFinite(cooldown) || cooldown < 10 || cooldown > 10) {
      message(autoStatus, "Use a confidence threshold of 50–75% and a cooldown of 10–10 seconds.", true);
      return;
    }
    if (!laptopCameraStream || pendingCapture) return;
    automaticEnabled = true;
    const generation = ++automaticGeneration;
    gate.reset();
    controls();
    message(autoStatus, "Loading cat detection model. Internet is required for the model download…");
    try {
      await ensureModel();
      if (!automaticEnabled || generation !== automaticGeneration || !laptopCameraStream) return;
      message(autoStatus, document.hidden ? "Automatic capture paused while this page is hidden." : "Cat detection ready. Scanning webcam…");
      scheduleDetection(generation);
    } catch (error) {
      if (generation === automaticGeneration) stopAutomatic(error.message, true);
    }
  }

  function releaseViewer() {
    viewerGeneration++;
    viewerRecord = null;
    el("deleteCaptureDialogBtn").disabled = true;
    el("captureDialogImage").removeAttribute("src");
    el("captureDialogImage").hidden = true;
    el("downloadCaptureBtn").hidden = true;
    if (viewerUrl) URL.revokeObjectURL(viewerUrl);
    viewerUrl = null;
  }

  function releaseGallery() {
    galleryUrls.forEach(url => URL.revokeObjectURL(url));
    galleryUrls = [];
  }

  async function openCapture(record) {
    releaseViewer();
    const generation = viewerGeneration;
    viewerRecord = record;
    dialog.showModal();
    el("captureDialogTitle").textContent = `${finderPawsCaptureLabel(record)} — ${formatDateTime(record.capturedAt)}`;
    el("captureDialogStatus").textContent = "Loading full picture…";
    const download = el("downloadCaptureBtn");
    download.hidden = true;
    try {
      const blob = await request("capture_image", { parameters: { id: record.id }, image: true });
      if (!dialog.open || generation !== viewerGeneration) return;
      viewerUrl = URL.createObjectURL(blob);
      el("captureDialogImage").src = viewerUrl;
      el("captureDialogImage").hidden = false;
      el("captureDialogStatus").textContent = record.source === "automatic"
        ? `Cat confidence: ${Math.round(record.confidence * 100)}%. Threshold: ${Math.round(record.threshold * 100)}%.`
        : (record.source === "hardware" ? (record.confidence !== null ? `Pi cat detection: ${Math.round(record.confidence*100)}%. Model: ${record.model}.` : "Pi manual/simulation capture — species unverified.") : "Manual capture — a cat detection was not required.");
      download.href = viewerUrl;
      download.download = record.filename;
      download.hidden = false;
      el("deleteCaptureDialogBtn").disabled = deletingIds.has(record.id);
    } catch (error) {
      if (dialog.open && generation === viewerGeneration) el("captureDialogStatus").textContent = error.message;
    }
  }

  window.finderPawsOpenHardwareCapture = async id => {
    try {const result=await request("capture_record",{parameters:{id}});await openCapture(result.capture);}
    catch(error){message(galleryStatus,error.message,true);if(!galleryDialog.open)galleryDialog.showModal();}
  };

  async function deleteCapture(record, button) {
    if (deletingIds.has(record.id)) return;
    if (!window.confirm(`Delete this saved picture from the server?\n${formatDateTime(record.capturedAt)}\nThis removes it for all admins.`)) return;
    deletingIds.add(record.id);
    button.disabled = true;
    message(galleryStatus, "Deleting picture…");
    try {
      const result = await request("capture_delete", { parameters: { id: record.id }, method: "DELETE" });
      if (viewerRecord?.id === record.id) dialog.close();
      if (latestSavedCaptureId === record.id) {
        latestSavedImage = "";
        latestSavedCaptureId = null;
        monitoringData.camera.latestImage = "";
        monitoringData.camera.lastCapture = null;
        renderCameraDetection(); renderHardwareStatus();
      }
      addMonitoringEvent("Photo Deleted", "An administrator deleted a saved camera picture.", "warning", "camera-photo-deleted");
      await loadGallery(galleryOffset);
      if (result.cleanupPending) message(galleryStatus, "Picture removed from the gallery. The server could not finish deleting its private file; check server permissions.", true);
    } catch (error) {
      message(galleryStatus, `Picture was not confirmed deleted: ${error.message} Refresh and retry.`, true);
      if (viewerRecord?.id === record.id) el("captureDialogStatus").textContent = `Delete failed: ${error.message}`;
    } finally {
      deletingIds.delete(record.id);
      button.disabled = false;
    }
  }

  async function loadGallery(offset = 0) {
    if (!authorized) return;
    galleryController?.abort();
    galleryController = new AbortController();
    const signal = galleryController.signal;
    const version = ++galleryVersion;
    refresh.disabled = previous.disabled = next.disabled = true;
    message(galleryStatus, "Loading saved picture shortcuts…");
    try {
      const result = await request("capture_list", { parameters: { offset: String(offset), source: sourceFilter.value, day: dayFilter.value }, signal });
      if (version !== galleryVersion) return;
      if (offset > 0 && result.captures.length === 0) { await loadGallery(Math.max(0, offset - 24)); return; }
      gallery.replaceChildren();
      galleryOffset = offset;
      galleryHasMore = result.hasMore;
      el("captureGalleryCount").textContent = String(result.totalCount ?? result.captures.length);
      message(galleryStatus, result.captures.length ? `Showing ${offset + 1}–${offset + result.captures.length}. Select a shortcut to open its picture.` : "No saved pictures for this filter.");
      el("captureGalleryPage").textContent = `Page ${Math.floor(offset / 24) + 1}`;
      for (const record of result.captures) {
        const row = document.createElement("article");
        row.className = "capture-gallery-row";
        const card = document.createElement("button");
        card.type = "button"; card.className = "capture-gallery-card";
        const icon = document.createElement("span");
        icon.className = "capture-file-icon"; icon.innerHTML = fpIcon("images"); icon.setAttribute("aria-hidden", "true");
        const info = document.createElement("span"); info.className = "capture-row-text";
        const title = document.createElement("strong");
        title.textContent = finderPawsCaptureLabel(record);
        const time = document.createElement("span"); time.textContent = formatDateTime(record.capturedAt);
        const detail = document.createElement("small");
        detail.textContent = `${record.trapId}${record.confidence === null ? "" : ` · Cat ${Math.round(record.confidence * 100)}%`}`;
        info.append(title, time, detail); card.append(icon, info);
        card.addEventListener("click", () => openCapture(record));
        const remove = document.createElement("button");
        remove.type = "button"; remove.className = "danger-outline-btn capture-delete-btn"; remove.textContent = "Delete";
        remove.setAttribute("aria-label", `Delete ${title.textContent} from ${time.textContent}`);
        remove.disabled = deletingIds.has(record.id);
        remove.addEventListener("click", () => deleteCapture(record, remove));
        row.append(card, remove); gallery.append(row);
      }
      // No image bytes are downloaded until an admin opens a picture shortcut.
    } catch (error) {
      if (version === galleryVersion) {
        galleryHasMore = false;
        message(galleryStatus, `Gallery unavailable: ${error.message} Check MySQL and database setup.`, true);
      }
    } finally {
      if (version === galleryVersion) {
        refresh.disabled = false; previous.disabled = galleryOffset === 0; next.disabled = !galleryHasMore;
      }
    }
  }

  async function verifyAdmin() {
    try {
      const result = await request("profile");
      if (result.user?.role !== "admin") throw new Error("Only administrators can use this page.");
      authorized = true;
      controls();
      message(captureStatus, "Ready. Manual and automatic pictures are saved to the admin gallery.");
      await refreshCameras();
      loadGallery(0);
    } catch (error) {
      message(captureStatus, `Server connection unavailable: ${error.message}`, true);
      message(galleryStatus, "Start MySQL and the PHP server, then select Refresh Gallery to reconnect.", true);
    }
  }

  start.addEventListener("click", async () => {
    if (!authorized || laptopCameraStream || cameraPending) return;
    cameraPending = true;
    const generation = ++cameraGeneration;
    controls();
    message(captureStatus, "Opening webcam. Allow camera access when the browser asks.");
    try {
      if (!navigator.mediaDevices?.getUserMedia) throw new Error("Use localhost or HTTPS in a browser with webcam support.");
    const stream = await navigator.mediaDevices.getUserMedia({
      video: {
        width: { ideal: 640 },
        height: { ideal: 480 },
        frameRate: { ideal: 15, max: 15 },
        ...(cameraSelect.value
          ? { deviceId: { exact: cameraSelect.value } }
          : {})
      },
      audio: false
    });
      if (generation !== cameraGeneration) { stream.getTracks().forEach(track => track.stop()); return; }
      laptopCameraStream = stream;
      stream.getVideoTracks().forEach(track => track.addEventListener("ended", () => {
        stopCamera();
        message(captureStatus, "Webcam disconnected. Reconnect it and start the camera again.", true);
        addMonitoringEvent("Camera Disconnected", "The webcam stream ended.", "warning", "camera-disconnected");
      }));
      video.srcObject = stream;
      video.hidden = false;
      await video.play();
      const cameraSettings = stream.getVideoTracks()[0].getSettings();
      message(
        captureStatus,
        `Camera: ${cameraSettings.width}x${cameraSettings.height} @ ${cameraSettings.frameRate} FPS`
      );
      if (generation !== cameraGeneration) return;
      monitoringData.camera.connected = true;
      renderHardwareStatus();
      renderCameraDetection();
      message(
        captureStatus,
        `Webcam is live — ${cameraSettings.width}x${cameraSettings.height} @ ${cameraSettings.frameRate} FPS.`
      );
      addMonitoringEvent("Camera Started", "The selected webcam has been started.", "success", "camera-started");
      await refreshCameras();
    } catch (error) {
      if (generation === cameraGeneration) {
        stopCamera();
        message(captureStatus, `Webcam could not start: ${error.message}`, true);
      }
    } finally {
      if (generation === cameraGeneration) cameraPending = false;
      controls();
    }
  });
  stop.addEventListener("click", () => {
    stopCamera();
    message(captureStatus, pendingCapture ? "Webcam stopped. Retry Save to keep the pending picture." : "Webcam stopped. Saved pictures remain in the gallery.");
  });
  manual.addEventListener("click", async () => {
    if (saving || pendingCapture) return;
    try {
      const canvas = document.createElement("canvas");
      const capturedAt = drawFrame(canvas, 1600);
      await captureFrame(canvas, "manual", capturedAt);
    } catch (error) { message(captureStatus, error.message, true); }
  });
  automatic.addEventListener("click", () => automaticEnabled ? stopAutomatic() : startAutomatic());
  retry.addEventListener("click", savePendingCapture);
  discard.addEventListener("click", () => {
    if (saving) return;
    pendingCapture = null;
    message(captureStatus, "Pending picture discarded. You can capture again.");
    controls();
  });
  refresh.addEventListener("click", () => authorized ? loadGallery(0) : verifyAdmin());
  previous.addEventListener("click", () => loadGallery(Math.max(0, galleryOffset - 24)));
  next.addEventListener("click", () => loadGallery(galleryOffset + 24));
  sourceFilter.addEventListener("change", () => loadGallery(0));
  dayFilter.addEventListener("change", () => loadGallery(0));
  const showGallery = () => { if (!galleryDialog.open) galleryDialog.showModal(); authorized ? loadGallery(0) : verifyAdmin(); };
  el("captureGalleryLauncher").addEventListener("click", showGallery);
  el("openCaptureGalleryBtn").addEventListener("click", showGallery);
  el("closeCaptureGalleryBtn").addEventListener("click", () => galleryDialog.close());
  el("deleteCaptureDialogBtn").addEventListener("click", () => { if (viewerRecord) deleteCapture(viewerRecord, el("deleteCaptureDialogBtn")); });
  el("closeCaptureDialogBtn").addEventListener("click", () => dialog.close());
  dialog.addEventListener("close", releaseViewer);
  document.addEventListener("visibilitychange", () => {
    if (!automaticEnabled) return;
    gate.reset();
    if (document.hidden) {
      clearTimeout(automaticTimer);
      message(autoStatus, "Automatic capture paused while this page is hidden. Return to this page to resume.");
    } else if (model) scheduleDetection(automaticGeneration);
  });
  navigator.mediaDevices?.addEventListener("devicechange", refreshCameras);
  window.addEventListener("pagehide", () => {
    stopCamera();
    galleryController?.abort();
    releaseGallery();
    releaseViewer();
  });
  window.addEventListener("pageshow", event => {
    if (event.persisted) loadGallery(0);
  });
  controls();
  await verifyAdmin();
}
