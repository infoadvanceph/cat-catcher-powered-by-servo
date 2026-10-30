/* Location belongs to THIS admin browser device; no trap coordinates are invented. */
function validAdminPosition(position) {
  const c=position?.coords;
  return !!c && Number.isFinite(c.latitude) && c.latitude>=-90 && c.latitude<=90
    && Number.isFinite(c.longitude) && c.longitude>=-180 && c.longitude<=180
    && Number.isFinite(c.accuracy) && c.accuracy>=0;
}
function initializeAdminLocation() {
  const el=id=>document.getElementById(id);
  const locate=el("locateAdminBtn"),stop=el("stopAdminLocationBtn"),center=el("centerAdminMapBtn"),follow=el("followAdminLocation");
  let map=null,marker=null,circle=null,watchId=null,generation=0,tracking=false;
  let lastErrorCode=null;
  const gps=monitoringData.gps;
  function refresh(recenter=false) {
    const known=gps.valid;
    el("gpsTrapId").textContent="Admin device";
    el("gpsLatitude").textContent=known ? gps.latitude.toFixed(6) : "--";
    el("gpsLongitude").textContent=known ? gps.longitude.toFixed(6) : "--";
    el("adminLocationAccuracy").textContent=known ? `± ${Math.round(gps.accuracy)} m` : "--";
    el("gpsDetailLastUpdate").textContent=formatDateTime(gps.lastUpdate);
    const state=gps.state;
    el("gpsReadingStatus").textContent=state==="tracking" ? "Tracking admin device" : state==="searching" ? "Getting location…"
      : state==="stopped" ? (known ? "Last known · tracking stopped" : "Stopped") : state==="error" ? (known ? "Last known · update unavailable" : "Location unavailable") : "Not started";
    el("gpsLocationBadge").textContent=state==="tracking" ? "LOCATION ACTIVE" : state==="searching" ? "LOCATING…" : state==="stopped" ? "STOPPED" : state==="error" ? "UNAVAILABLE" : "NOT STARTED";
    el("gpsLocationBadge").classList.toggle("tracking",state==="tracking");
    el("gpsLocationBadge").classList.toggle("warning",state==="error");
    locate.disabled=tracking;stop.disabled=!tracking;center.disabled=!known || !map;
    if(map && known) {
      const point=[gps.latitude,gps.longitude];
      if(!marker){marker=L.marker(point).addTo(map);circle=L.circle(point,{radius:gps.accuracy,color:"#e9772b",fillOpacity:.12,weight:1}).addTo(map);}
      else{marker.setLatLng(point);circle.setLatLng(point);circle.setRadius(gps.accuracy);}
      marker.bindPopup(state==="tracking" ? "Admin device location" : "Last known admin device location");
      if(recenter || follow.checked) map.setView(point,gps.accuracy>5000 ? 11 : gps.accuracy>500 ? 14 : 16);
    }
    renderHardwareStatus();
  }
  function note(text,error=false) {el("adminLocationMessage").textContent=text;el("adminLocationMessage").classList.toggle("capture-error",error);}
  function end(state="stopped") {
    generation++;tracking=false;
    if(watchId!==null){navigator.geolocation?.clearWatch(watchId);watchId=null;}
    gps.connected=false;gps.state=state;refresh();
  }
  if(typeof L!=="undefined") {
    map=L.map("trapMap").setView([12.8797,121.7740],5);
    L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png",{maxZoom:19,attribution:"© OpenStreetMap contributors"}).addTo(map);
    map.on("dragstart",()=>{follow.checked=false;});
    if (typeof ResizeObserver !== "undefined") {
      const observer=new ResizeObserver(()=>map.invalidateSize());
      observer.observe(el("trapMap"));
    }
  } else el("trapMap").textContent="Map unavailable. Location coordinates will still appear after you allow access.";
  locate.addEventListener("click",()=>{
    if(tracking) return;
    if(!navigator.geolocation){note("This browser does not support device location.",true);gps.state="error";refresh();return;}
    if(window.isSecureContext===false){note("Open the system through localhost or HTTPS to use device location.",true);gps.state="error";refresh();return;}
    const current=++generation;tracking=true;gps.connected=false;gps.state="searching";lastErrorCode=null;refresh();
    note("Getting your device location. Choose Allow when the browser asks.");
    addMonitoringEvent("Location Started","Admin device location was requested.","success","admin-location-started");
    try {
      const id=navigator.geolocation.watchPosition(position=>{
        if(!tracking || generation!==current) return;
        if(!validAdminPosition(position)){gps.state="error";gps.connected=false;refresh();note("The device returned an invalid location. Waiting for another reading.",true);return;}
        gps.latitude=position.coords.latitude;gps.longitude=position.coords.longitude;gps.accuracy=position.coords.accuracy;gps.valid=true;
        const time=new Date(Number.isFinite(position.timestamp) ? position.timestamp : Date.now());
        gps.lastUpdate=(Number.isNaN(time.getTime()) ? new Date() : time).toISOString();
        gps.connected=true;gps.state="tracking";refresh();note("Following this admin device. The shaded area shows the reported accuracy estimate.");
        if(lastErrorCode!==null) addMonitoringEvent("Location Restored","Admin device location updates resumed.","success","admin-location-restored");
        lastErrorCode=null;
      },error=>{
        if(!tracking || generation!==current) return;
        const text=error.code===1 ? "Location permission was denied. Allow location access in browser settings, then select Locate Me."
          : error.code===3 ? "Location request timed out. Waiting for another reading, or stop and retry."
          : "Device location is unavailable. Check your connection and device location settings.";
        if(lastErrorCode!==error.code) addMonitoringEvent("Location Unavailable",text,"warning","admin-location-error");
        lastErrorCode=error.code;
        if(error.code===1) end("error");else{gps.connected=false;gps.state="error";refresh();}
        note(text,true);
      },{enableHighAccuracy:true,maximumAge:0,timeout:20000});
      if(tracking && generation===current) watchId=id;else navigator.geolocation.clearWatch(id);
    } catch(error) {end("error");note(`Location could not start: ${error.message}`,true);}
  });
  stop.addEventListener("click",()=>{end();note(gps.valid ? "Location tracking stopped. The map shows your last known reading." : "Location tracking stopped.");addMonitoringEvent("Location Stopped","Admin device location tracking was stopped.","warning","admin-location-stopped");});
  center.addEventListener("click",()=>{follow.checked=true;refresh(true);map?.invalidateSize();});
  follow.addEventListener("change",()=>{if(follow.checked) refresh(true);});
  window.addEventListener("pagehide",()=>end());
  window.addEventListener("pageshow",event=>{if(event.persisted){map?.invalidateSize();note("Select Locate Me to start device location again.");}});
  refresh();
}
