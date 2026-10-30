/* FinderPaws monitoring: actual browser camera/location and unified activity. */
let monitoringData = {
  trapId: "TRAP-001", lastSeen: null,
  raspberryPi: { connected: false },
  camera: { connected: false, latestImage: "", lastCapture: null },
  gps: { source: "admin", connected: false, valid: false, latitude: null,
    longitude: null, accuracy: null, lastUpdate: null, state: "idle" },
  door: { sensorConnected: false, status: "unknown" },
  detection: { catDetected: null, confidence: null, detectedAt: null }
};
let laptopCameraStream = null;
function loadMonitoringEvents() {
  try {
    const events=JSON.parse(localStorage.getItem("finderPawsMonitoringSystemEvents")||"[]");
    return Array.isArray(events) ? events.filter(event=>event && typeof event === "object") : [];
  } catch { return []; }
}
let monitoringEvents=loadMonitoringEvents();
let monitoringEventCounter=monitoringEvents.length;
function saveMonitoringEvents() {
  try {localStorage.setItem("finderPawsMonitoringSystemEvents",JSON.stringify(monitoringEvents));}
  catch {console.warn("Monitoring history could not be saved in this browser.");}
}
function escapeMonitoringText(value) {
  return String(value??"").replaceAll("&","&amp;").replaceAll("<","&lt;")
    .replaceAll(">","&gt;").replaceAll('"',"&quot;").replaceAll("'","&#039;");
}
function addMonitoringEvent(eventName,message,severity="warning",dedupKey=eventName) {
  const event={id:`EVENT-${Date.now()}-${++monitoringEventCounter}`,
    trapId:dedupKey.startsWith("admin-location") ? "Admin device" : monitoringData.trapId,
    eventName,message,severity,dedupKey,read:false,timestamp:new Date().toISOString()};
  monitoringEvents.unshift(event);saveMonitoringEvents();renderMonitoringEvents();return event;
}
function renderMonitoringEvents() {
  const badge=document.getElementById("notificationCountBadge");
  const unread=monitoringEvents.filter(event=>!event.read).length;
  badge.textContent=`${unread} UNREAD`;badge.classList.toggle("has-unread",unread>0);
  document.getElementById("monitoringNotificationList").innerHTML=monitoringEvents.length
    ? monitoringEvents.slice(0,12).map(event=>{
      const key=String(event.dedupKey||"");
      const target=key.startsWith("admin-location") || key.startsWith("gps") ? "gpsMonitoringSection"
        : key.includes("camera") || key.includes("photo") || key.includes("cat-") ? "cameraMonitoringSection" : "hardwareMonitoringSection";
      return `<button type="button" class="monitoring-notification-item ${event.read ? "notification-read" : "notification-unread"}" data-target-section="${target}" data-event-id="${escapeMonitoringText(event.id)}"><strong>${escapeMonitoringText(event.eventName)}</strong><p>${escapeMonitoringText(event.message)}</p><small>${escapeMonitoringText(formatDateTime(event.timestamp))}</small></button>`;
    }).join("") : '<div class="monitoring-empty-state">No monitoring events yet. Camera and location activity will appear here.</div>';
  document.getElementById("monitoringHistoryBody").innerHTML=monitoringEvents.length
    ? monitoringEvents.map(event=>`<tr><td>${escapeMonitoringText(event.trapId)}</td><td>${escapeMonitoringText(event.eventName)}</td><td>${escapeMonitoringText(formatDateTime(event.timestamp))}</td><td><span class="history-status-badge ${event.read ? "history-read" : "history-unread"}">${event.read ? "Read" : "Unread"}</span></td></tr>`).join("")
    : '<tr><td colspan="4">No monitoring events recorded yet.</td></tr>';
}
function selectActivityTab(name,focus=false) {
  for(const key of ["alerts","history","status"]) {
    const tab=document.getElementById(key+"Tab");
    const selected=key===name;
    tab.setAttribute("aria-selected",String(selected));tab.tabIndex=selected ? 0 : -1;
    document.getElementById(key+"Panel").hidden=!selected;
    if(selected && focus) tab.focus();
  }
}
function renderHardwareStatus() {
  const text=(id,value)=>{document.getElementById(id).textContent=value;};
  text("piStatus",monitoringData.raspberryPi.connected ? "Connected" : "Waiting for device");
  text("piLastSeen",`Last seen: ${formatDateTime(monitoringData.lastSeen)}`);
  text("cameraStatus",monitoringData.camera.connected ? "Connected" : "Not started");
  text("cameraLastCapture",`Last capture: ${formatDateTime(monitoringData.camera.lastCapture)}`);
  text("doorStatus",monitoringData.door.status==="closed" ? "Closed" : monitoringData.door.status==="open" ? "Open" : "Unknown");
  text("doorSensorStatus",monitoringData.door.sensorConnected ? "Sensor: Connected" : "Sensor: Not connected");
  const gps=monitoringData.gps;
  text("gpsStatus",gps.connected ? "Location active" : gps.state==="searching" ? "Locating…" : gps.state==="stopped" ? "Stopped" : gps.state==="error" ? "Unavailable" : "Not started");
  text("gpsLastUpdate",`Last reading: ${formatDateTime(gps.lastUpdate)}`);
  const latest=[monitoringData.camera.lastCapture,gps.lastUpdate,monitoringData.lastSeen].filter(Boolean).sort().at(-1);
  text("hardwareLastUpdate",`Last update: ${formatDateTime(latest)}`);
}
document.addEventListener("DOMContentLoaded",()=>{
  renderHardwareStatus();renderCameraDetection();renderMonitoringEvents();
  initializeAdminLocation();initializeCameraMonitoring();
  selectActivityTab("alerts");
  ["alerts","history","status"].forEach((key,index,keys)=>{
    const tab=document.getElementById(key+"Tab");
    tab.addEventListener("click",()=>selectActivityTab(key));
    tab.addEventListener("keydown",event=>{
      let next=null;
      if(event.key==="ArrowRight") next=keys[(index+1)%keys.length];
      if(event.key==="ArrowLeft") next=keys[(index+keys.length-1)%keys.length];
      if(event.key==="Home") next=keys[0];
      if(event.key==="End") next=keys.at(-1);
      if(next){event.preventDefault();selectActivityTab(next,true);}
    });
  });
  document.getElementById("markAllNotificationsReadBtn").addEventListener("click",()=>{
    monitoringEvents.forEach(event=>event.read=true);saveMonitoringEvents();renderMonitoringEvents();
  });
  document.getElementById("clearMonitoringHistoryBtn").addEventListener("click",()=>{
    if(!window.confirm("Clear monitoring history saved in this browser? Saved pictures will remain.")) return;
    monitoringEvents=[];saveMonitoringEvents();renderMonitoringEvents();
  });
  document.getElementById("monitoringNotificationList").addEventListener("click",event=>{
    const button=event.target.closest(".monitoring-notification-item");if(!button) return;
    const selected=monitoringEvents.find(item=>item.id===button.dataset.eventId);
    if(selected){selected.read=true;saveMonitoringEvents();renderMonitoringEvents();}
    if(selected?.captureId && window.finderPawsOpenHardwareCapture){window.finderPawsOpenHardwareCapture(selected.captureId);return;}
    if(button.dataset.targetSection==="hardwareMonitoringSection") selectActivityTab("status");
    document.getElementById(button.dataset.targetSection)?.scrollIntoView({behavior:"smooth",block:"start"});
  });
});

function setStatusClass(element, type) {

  if (!element) return;

  element.classList.remove(
    "status-online",
    "status-warning",
    "status-offline"
  );

  if (type === "online") {
    element.classList.add("status-online");
  }

  if (type === "warning") {
    element.classList.add("status-warning");
  }

  if (type === "offline") {
    element.classList.add("status-offline");
  }

}


function formatDateTime(value) {

  if (!value) {
    return "--";
  }

  const date = new Date(value);

  if (Number.isNaN(date.getTime())) {
    return "--";
  }

  return date.toLocaleString();

}


function renderCameraDetection() {

  const camera = monitoringData.camera;
  const detection = monitoringData.detection;
  const door = monitoringData.door;


  const latestCapture =
    document.getElementById(
      "latestCapture"
    );

  const cameraPlaceholder =
    document.getElementById(
      "cameraPlaceholder"
    );

  const cameraCaptureTime =
    document.getElementById(
      "cameraCaptureTime"
    );


  const detectionTrapId =
    document.getElementById(
      "detectionTrapId"
    );

  const detectionResult =
    document.getElementById(
      "detectionResult"
    );

  const detectionConfidence =
    document.getElementById(
      "detectionConfidence"
    );

  const detectionTime =
    document.getElementById(
      "detectionTime"
    );

  const detectionDoorStatus =
    document.getElementById(
      "detectionDoorStatus"
    );

  const detectionStatusBadge =
    document.getElementById(
      "detectionStatusBadge"
    );


  if (latestCapture) {
    if (camera.latestImage) latestCapture.src = camera.latestImage;
    latestCapture.hidden = camera.connected || !camera.latestImage;
  }
  if (cameraPlaceholder) cameraPlaceholder.hidden = camera.connected || !!camera.latestImage;

  if (cameraCaptureTime) {

    cameraCaptureTime.textContent =
      camera.lastCapture
        ? `Captured: ${
            formatDateTime(
              camera.lastCapture
            )
          }`
        : "No image captured yet";

  }


  /* =========================
     TRAP ID
     ========================= */

  if (detectionTrapId) {

    detectionTrapId.textContent =
      monitoringData.trapId || "--";

  }


  /* =========================
     CAT DETECTION RESULT
     ========================= */

  if (detectionResult) {

    detectionResult.textContent =
      detection.catDetected === true ? "Cat Detected"
        : detection.catDetected === false ? "No Cat Detected" : "Detection not started";


    setStatusClass(
      detectionResult,
      detection.catDetected
        ? "online"
        : "warning"
    );

  }


  /* =========================
     CONFIDENCE
     ========================= */

  if (detectionConfidence) {

    detectionConfidence.textContent =
      detection.catDetected && Number.isFinite(detection.confidence)
        ? `${Math.round(
            detection.confidence * 100
          )}%`
        : "--";

  }


  /* =========================
     DETECTION TIME
     ========================= */

  if (detectionTime) {

    detectionTime.textContent =
      detection.detectedAt
        ? formatDateTime(
            detection.detectedAt
          )
        : "--";

  }


  /* =========================
     DOOR STATUS
     ========================= */

  if (detectionDoorStatus) {

    detectionDoorStatus.textContent =
      door.status === "closed" ? "Closed"
        : door.status === "open" ? "Open" : "Unknown";


    setStatusClass(
      detectionDoorStatus,
      door.status === "closed"
        ? "online"
        : "warning"
    );

  }


  /* =========================
     DETECTION BADGE
     ========================= */

  if (detectionStatusBadge) {

    detectionStatusBadge.classList.remove(
      "detected",
      "no-detection",
      "warning"
    );


    if (detection.catDetected) {

      detectionStatusBadge.textContent =
        "CAT DETECTED";

      detectionStatusBadge.classList.add(
        "detected"
      );

    } else {

      detectionStatusBadge.textContent =
        detection.catDetected === false ? "NO DETECTION" : "DETECTION OFF";

      detectionStatusBadge.classList.add(
        "no-detection"
      );

    }

  }

}