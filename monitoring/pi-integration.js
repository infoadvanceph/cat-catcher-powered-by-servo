/* Pi integration in the EXISTING FinderPaws Monitoring page. */
function finderPawsCaptureLabel(record) {
  if(record.source==='hardware'&&Number.isFinite(record.confidence))return 'Pi cat detection capture';
  return record.source === 'hardware'
    ? (String(record.model || '').includes('simulation') ? 'Pi simulation capture' : 'Pi hardware capture')
    : record.source === 'automatic' ? 'Cat auto capture' : 'Manual capture';
}
document.addEventListener('DOMContentLoaded', () => {
  'use strict';
  const byId = id => document.getElementById(id);
  const section = byId('cameraMonitoringSection');
  if (!section || byId('piHardwareContent')) return;
  const legacyLayout = section.querySelector('.camera-controls-layout');
  const legacyDetails = section.querySelector('.detection-details-card');
  const toolbar = document.createElement('div');
  toolbar.className = 'pi-source-toolbar';
  toolbar.innerHTML = `<label class="field-label">Monitoring source<select id="piSource"><option value="pi">Raspberry Pi trap</option><option value="browser">Laptop webcam demo</option></select></label><span id="piConnectionBadge" class="badge">CHECKING PI</span>`;
  section.querySelector('.section-heading').after(toolbar);
  const content = document.createElement('div');content.id='piHardwareContent';
  content.innerHTML = `<div id="piConnectionNote" class="pi-connection-note">Connect your paired Raspberry Pi to receive its hardware status.</div>
  <div class="pi-control-grid"><div><div class="pi-preview-box"><img id="piPreview" alt="Raspberry Pi USB webcam preview" hidden><p id="piPreviewNote">Pi camera is off or unavailable.</p></div><p id="piLastCapture" class="muted-note">No Pi image saved to the gallery yet.</p></div>
  <aside class="pi-controls"><h3>Trap Hardware Controls</h3><div id="piSensorRows"></div>
  <dl class="pi-meta"><dt>Detection</dt><dd id="piDetectionState">Unknown</dd><dt>Servo</dt><dd id="piRelayState">Disabled</dd><dt>Gate position</dt><dd id="piDoorPosition">Unknown</dd><dt>Cat confidence</dt><dd id="piCatConfidence">--</dd><dt>Automatic closing</dt><dd id="piAutoCloseState">Disabled</dd></dl>
  <div class="pi-buttons"><button type="button" class="primary-btn" data-pi-command="camera_on">Camera On</button><button type="button" class="secondary-btn" data-pi-command="camera_off">Camera Off</button><button type="button" class="secondary-btn" data-pi-command="capture">Capture Photo</button><button type="button" class="primary-btn" data-pi-command="arm">Arm Detection</button><button type="button" class="danger-outline-btn" data-pi-command="disarm">Disarm / Stop Gate</button><button type="button" class="secondary-btn" data-pi-command="gate_open">Open Gate</button><button type="button" class="secondary-btn" data-pi-command="gate_close">Close Gate</button><button type="button" class="danger-outline-btn" data-pi-command="gate_stop">Stop Gate</button><button type="button" class="secondary-btn" data-pi-command="gate_reset">Reset Gate Fault</button><button type="button" class="secondary-btn" data-pi-command="gate_confirm_open">Naka-open na (walang ikot)</button><button type="button" class="secondary-btn" data-pi-command="gate_confirm_closed">Naka-close na (walang ikot)</button><button type="button" class="secondary-btn" id="piBrowsePhotos">Browse Photos</button></div>
  <p class="muted-note">Arm Detection: cat photo muna, saka automatic Close. Open/Close: 1 segundo. Kapag hindi alam ang posisyon, piliin ang Naka-open na o Naka-close na ayon sa aktuwal na gate; walang ikot ang dalawang button na iyon. Pagkatapos ng Stop sa gitna ng ikot, itakda ulit ang posisyon. Ang recorded position ay hindi sensor reading.</p>
  <p id="piMessage" class="pi-message" role="status" aria-live="polite"></p><div id="piCommands" class="pi-command-list"></div>
  <details class="pi-pairing"><summary>Raspberry Pi connection setup</summary><label class="field-label">Device ID<input id="piDeviceId" value="TRAP-001" maxlength="64" autocomplete="off"></label>
  <div class="pi-buttons"><button id="piSetup" type="button" class="secondary-btn">Set up integration</button><button id="piPair" type="button" class="primary-btn">Pair New Pi</button><button id="piRotate" type="button" class="danger-outline-btn">Rotate Pairing Key</button></div>
  <p class="muted-note">Pair once. Rotating a key disconnects the previous Pi credential and requires reconfiguration.</p><textarea id="piPairingKey" readonly hidden aria-label="One-time Pi pairing key"></textarea><button id="piCopyKey" type="button" class="secondary-btn" hidden>Copy Pairing Key</button><p id="piSetupHint" class="muted-note"></p></details></aside></div>`;
  toolbar.after(content);
  const source = byId('piSource');
  const deviceInput=byId('piDeviceId');
  source.value=localStorage.getItem('finderPawsHardwareSource')||'pi';
  deviceInput.value=localStorage.getItem('finderPawsHardwareDevice')||'TRAP-001';
  const filter=byId('captureSourceFilter');
  if (filter && ![...filter.options].some(o=>o.value==='hardware')) filter.add(new Option('Pi hardware / simulation','hardware'));
  let snapshot=null,polling=false,previewBusy=false,previewURL=null,lastGalleryId=null,sensorSignature='',commandSignature='',previewGeneration=0;
  let seen=[];try{seen=JSON.parse(localStorage.getItem('finderPawsPiSeenEvents')||'[]');}catch{}
  const seenEvents=new Set(Array.isArray(seen)?seen:[]);
  const manualActions=new Set(['gate_open','gate_close','gate_stop','disarm','gate_reset','gate_confirm_open','gate_confirm_closed']);
  let directStatus=null,directSeen=0,directPolling=false,movementRequestBusy=false,directNotice='';
  const directFresh=()=>directStatus!==null&&performance.now()-directSeen<2000;
  const piMode=()=>source.value==='pi';
  const device=()=>deviceInput.value.trim();
  const token=()=>{try{return JSON.parse(localStorage.getItem('finderPawsExistingSession')||'null')?.token||'';}catch{return '';}};
  function message(text,error=false){byId('piMessage').textContent=text;byId('piMessage').classList.toggle('pi-error',error);}
  async function request(action,{body,blob=false}={}){
    const url=new URL('../backend/php.index.php',location.href);url.search=new URLSearchParams({action,deviceId:device()});
    const r=await fetch(url,{method:body?'POST':'GET',headers:{Authorization:`Bearer ${token()}`,...(body?{'Content-Type':'application/json'}:{})},body:body?JSON.stringify(body):undefined,cache:'no-store',signal:AbortSignal.timeout(5000)});
    if(!r.ok){const detail=await r.json().catch(()=>({}));const error=Error(detail.error||`Request failed (${r.status})`);error.code=detail.errorCode;error.status=r.status;throw error;}
    return blob?r.blob():r.json();
  }
  function acceptDirect(status){
    const incoming=status?.manual_control,current=directStatus?.manual_control;
    if(current&&incoming&&current.runId===incoming.runId&&incoming.sampledAt<current.sampledAt)return;
    directStatus=status;directSeen=performance.now();
  }
  async function directRequest(action,{body,stop=false}={}){
    const url=new URL(stop?'http://127.0.0.1:8769/':'http://127.0.0.1:8768/');
    url.search=new URLSearchParams({action,deviceId:device()});
    const response=await fetch(url,{method:body?'POST':'GET',
      headers:{Authorization:'Bearer '+token(),...(body?{'Content-Type':'application/json'}:{})},
      body:body?JSON.stringify(body):undefined,cache:'no-store',signal:AbortSignal.timeout(1500)});
    const result=await response.json();
    if(!response.ok||result.error)throw Error(result.error||'Manual link unavailable');
    return result;
  }
  async function pollDirect(){
    if(directPolling||movementRequestBusy||!piMode())return;
    directPolling=true;const wanted=device(),queryStarted=performance.now();
    try{
      const result=await directRequest('manual_status');
      if(wanted!==device())return;
      acceptDirect(result.status);directNotice='';
      render(snapshot||{events:[],commands:[]});
    }catch(error){
      if(wanted!==device())return;
      if(directSeen>queryStarted)return;
      directStatus=null;
      const notice='Manual controls offline. Keep START_FAST_CONTROL.ps1 open.';
      if(directNotice!==notice){directNotice=notice;message(notice,true);}
      if(snapshot)render(snapshot);
    }finally{directPolling=false;}
  }
  function stopPreview(){
    previewGeneration++;
    const preview=byId('piPreview');
    preview.hidden=true;
    if(preview.hasAttribute('src'))preview.removeAttribute('src');
    if(previewURL){URL.revokeObjectURL(previewURL);previewURL=null;}
    byId('piPreviewNote').hidden=false;
  }
  function cameraIsOff(data){return data.status?.camera?.requested===false;}
  function canPreview(data){
    return piMode()&&data.online&&data.previewFresh&&
      !!data.status?.camera?.connected&&!cameraIsOff(data);
  }
  function previewNote(data){
    if(!data.online)return 'Pi offline. Preview unavailable.';
    if(cameraIsOff(data))return 'Camera is off.';
    return data.status?.camera?.error||'Waiting for a fresh Pi camera frame.';
  }
  function sourceChanged(){
    localStorage.setItem('finderPawsHardwareSource',source.value);
    legacyLayout.hidden=piMode();legacyDetails.hidden=piMode();content.hidden=!piMode();
    if(piMode()){
      byId('stopLaptopCameraBtn')?.click();
      section.querySelector('.section-heading p').textContent='Raspberry Pi camera detection, servo gate and saved photos.';
      if(snapshot)render(snapshot);
    }else{
      stopPreview();section.querySelector('.section-heading p').textContent='Laptop webcam preview and browser cat detection demo.';
      monitoringData.camera.connected=!!laptopCameraStream;
      monitoringData.camera.latestImage='';monitoringData.camera.lastCapture=null;
      renderHardwareStatus();renderCameraDetection();
    }
  }
  function importEvents(rows){
    let changed=false;
    for(const event of [...rows].reverse()){
      const key=`pi-${device()}-${event.id}`;
      if(!event?.id||seenEvents.has(key))continue;
      seenEvents.add(key);
      if(['SENSOR_BASELINE','HEARTBEAT','COMMAND_QUEUED'].includes(event.event))continue;
      const {id,time,event:name,...detail}=event;
      monitoringEvents.unshift({id:key,trapId:device(),eventName:({CAT_DETECTED:'Cat detected',PHOTO_SAVED:'Picture saved',GATE_MOVING:'Gate moving',GATE_STOPPED:'Gate stopped',DOOR_POSITION:'Gate position updated',AUTO_CLOSE_SKIPPED:'Automatic closing skipped'})[name]||`Pi: ${name}`,message:name==='PHOTO_SAVED'?(event.detectedClass==='cat'?`Cat picture saved (${Math.round((event.confidence||0)*100)}%). Select to view.`:'Picture saved. Select to view.'):JSON.stringify(detail),captureId:event.captureId||null,detectionId:event.detectionId||null,severity:/ERROR|FAILED|SKIPPED/.test(name)?'warning':'success',dedupKey:key,read:false,timestamp:time||new Date().toISOString()});changed=true;
    }
    if(seenEvents.size>1500){const keep=[...seenEvents].slice(-1000);seenEvents.clear();keep.forEach(k=>seenEvents.add(k));}
    localStorage.setItem('finderPawsPiSeenEvents',JSON.stringify([...seenEvents]));
    const photoLinks=new Map(rows.filter(e=>e.event==='PHOTO_SAVED'&&e.detectionId&&e.captureId).map(e=>[e.detectionId,e.captureId]));
    for(const item of monitoringEvents){if(item.detectionId&&photoLinks.has(item.detectionId)&&!item.captureId){item.captureId=photoLinks.get(item.detectionId);changed=true;}}
    if(changed){monitoringEvents=monitoringEvents.slice(0,500);saveMonitoringEvents();renderMonitoringEvents();}
  }
  // FINDERPAWS_AUTO_PHOTO_NOTICES_V1
  function renderAutomaticPhotoRows(data) {
    const list = byId('piCommands');
    if (!list) return;
    list.querySelectorAll('[data-auto-photo]').forEach(row => row.remove());
    const photos = [...(data.events || [])]
      .filter(event => event.event === 'PHOTO_SAVED' && event.captureId &&
        event.detectedClass === 'cat' && Number.isFinite(event.confidence))
      .sort((a, b) => Date.parse(b.time) - Date.parse(a.time));
    const unique = [...new Map(photos.map(event => [event.captureId, event])).values()].slice(0, 10);
    for (const event of unique.reverse()) {
      const row = document.createElement('button');
      row.type = 'button';
      row.className = 'pi-command-row';
      row.dataset.autoPhoto = event.captureId;
      row.style.cssText = 'width:100%;text-align:left;cursor:pointer;background:#edf9f0;border:0;border-bottom:1px solid #d7e7dc;padding:8px;color:#166534';
      const title = document.createElement('span');
      title.textContent = 'Auto photo saved';
      const detail = document.createElement('span');
      detail.textContent = `${formatDateTime(event.time)} · Cat ${Math.round(event.confidence * 100)}% · View`;
      row.append(title, detail);
      row.addEventListener('click', () => {
        if (window.finderPawsOpenHardwareCapture) window.finderPawsOpenHardwareCapture(event.captureId);
        else byId('piBrowsePhotos')?.click();
      });
      list.prepend(row);
    }
  }
  // FINDERPAWS_SERVO_STATE_V3
  function gatePosition(gate){
    return gate?.mode==='continuous_timed' ? gate.commanded_position||'unknown' : gate?.door_position||'unknown';
  }
  function render(data){
    if(directFresh())data={...data,online:true,paired:true,status:{...(data.status||{}),...directStatus}};
    snapshot=data;const status=data.status||{};const online=!!data.online;
    byId('piConnectionBadge').textContent=online?(status.simulated?'PI ONLINE · SIMULATION':'PI ONLINE · HARDWARE'):data.paired?'PI OFFLINE':'PI NOT PAIRED';
    byId('piPair').disabled=!!data.paired;byId('piRotate').disabled=!data.paired;
    byId('piConnectionNote').textContent=online?(status.simulated?'Connected to the Pi agent in simulation mode. Commands operate simulated components.':'Connected to the Pi camera agent. Check servo and detection status below.'):data.paired?'Start the Pi agent and keep the reverse SSH tunnel open.':'Open connection setup below and pair this Pi.';
    byId('piDetectionState').textContent=online?status.detection_state||'Unknown':'Unavailable';
    byId('piRelayState').textContent=online?(status.gate?.fault|| (status.gate?.moving?`Moving ${status.gate.moving}`:status.gate?.available?'Ready':'Disabled')):'Unavailable';
    const gate=status.gate||{}, timed=gate.mode==='continuous_timed', position=gatePosition(gate);
    byId('piDoorPosition').textContent=!online?'unknown':timed?
      (gate.pending?`Moving ${gate.pending}`:position==='unknown'?'Unknown — itakda ang posisyon':`${position} (recorded; walang position sensor)`):position;
    byId('piCatConfidence').textContent=online&&Number.isFinite(status.detection?.confidence)?`${Math.round(status.detection.confidence*100)}%`:'--';
    byId('piAutoCloseState').textContent=online&&status.gate?.auto_close?'Enabled':'Disabled';
    const toggle=byId('manualDoorToggleBtn');
    if(toggle&&piMode()){
      const known=['open','closed'].includes(position);
      toggle.disabled=!directFresh()||movementRequestBusy||!gate.available||!known||!!gate.pending||!!gate.moving;
      byId('manualDoorButtonText').textContent=!online?'Pi offline':!gate.available?'Servo unavailable':!known?'Gate position unknown':position==='open'?'Close Gate':'Open Gate';
    }
    content.querySelectorAll('[data-pi-command]').forEach(button=>{
      const action=button.dataset.piCommand;
      let disabled=!online;
      if(manualActions.has(action))disabled=!directFresh();
      if(['gate_stop','disarm'].includes(action))disabled=!online&&!directFresh();
      if(['gate_open','gate_close'].includes(action)&&movementRequestBusy)disabled=true;
      if(['gate_open','gate_close'].includes(action)){
        disabled=disabled||!gate.available;
        if(timed)disabled=disabled||position==='unknown'||!!gate.pending||!!gate.moving||
          (action==='gate_open'&&position==='open')||(action==='gate_close'&&position==='closed');
      }
      if(['gate_confirm_open','gate_confirm_closed'].includes(action)){
        button.hidden=!timed;
        disabled=disabled||!timed||!!gate.pending||!!gate.moving;
      }
      button.disabled=disabled;
    });
    byId('piSensorRows').replaceChildren();
    const nextCommandSignature=JSON.stringify(data.commands||[]);
    if(nextCommandSignature!==commandSignature){
      commandSignature=nextCommandSignature;
    const commands = byId('piCommands');commands.replaceChildren();for(const cmd of data.commands||[]){const row=document.createElement('div');row.className='pi-command-row';const name=document.createElement('span');name.textContent=cmd.action;const result=document.createElement('span');let detail='';try{detail=JSON.parse(cmd.result_json||'{}').detail||'';}catch{}result.textContent=cmd.state+(detail?`: ${detail}`:'');row.append(name,result);commands.append(row);}
    }
    if(data.capture){byId('piLastCapture').textContent=`Saved in FinderPaws gallery: ${formatDateTime(data.capture.captured_at)}`;if(lastGalleryId!==data.capture.id){lastGalleryId=data.capture.id;byId('refreshCaptureGalleryBtn')?.click();}}
    renderAutomaticPhotoRows(data);
    importEvents(data.events||[]);
    if(piMode()){
      monitoringData.trapId=device();monitoringData.raspberryPi.connected=online;monitoringData.lastSeen=data.lastSeen||null;
      monitoringData.camera.connected=online&&!!status.camera?.connected;monitoringData.camera.lastCapture=data.capture?.captured_at||null;
      monitoringData.door={sensorConnected:online&&!timed&&!!status.gate?.enabled,status:online?status.gate?.door_position||'unknown':'unknown'};monitoringData.detection=online?(status.detection||{catDetected:null,confidence:null,detectedAt:null}):{catDetected:null,confidence:null,detectedAt:null};
      renderHardwareStatus();byId('detectionStatusBadge').textContent=online?(status.armed?'CAMERA DETECTION ARMED':'CAMERA DETECTION DISARMED'):'PI UNAVAILABLE';
      if(!canPreview(data)){stopPreview();byId('piPreviewNote').textContent=previewNote(data);}
    }
  }
  async function poll(){
    if(polling)return;
    polling=true;
    const polledDevice=device();
    try{
      let data;
      // Only a failed status request can change the connection to unavailable.
      try{
        data=await request('pi_status');
      }catch(error){
        if(device()!==polledDevice)return;
        render({paired:snapshot?.paired||false,online:false,events:[],commands:[]});
        message(error.message,true);
        if(error.code==='HW_SETUP_REQUIRED')byId('piSetup').disabled=false;
        return;
      }
      if(device()!==polledDevice)return;
      render(data);
      if(!canPreview(data)||previewBusy)return;
      previewBusy=true;
      const generation=previewGeneration;
      try{
        const blob=await request('pi_preview',{blob:true});
        // Ignore a frame delivered after changing source/device or clearing preview.
        if(generation!==previewGeneration||device()!==polledDevice||!canPreview(data))return;
        const old=previewURL;
        previewURL=URL.createObjectURL(blob);
        byId('piPreview').src=previewURL;
        byId('piPreview').hidden=false;
        byId('piPreviewNote').hidden=true;
        if(old)URL.revokeObjectURL(old);
      }catch(error){
        if(generation!==previewGeneration||device()!==polledDevice||!piMode())return;
        // A camera-off/stale-frame race is not a lost Pi heartbeat.
        stopPreview();
        byId('piPreviewNote').textContent=previewNote(data);
      }finally{
        previewBusy=false;
      }
    }finally{
      polling=false;
    }
  }
  async function command(action,fields={}){
    const direct=manualActions.has(action),motion=['gate_open','gate_close'].includes(action);
    if(motion&&movementRequestBusy)return;
    const started=performance.now(),wanted=device();
    if(motion){movementRequestBusy=true;if(snapshot)render(snapshot);}
    try{
      const body={deviceId:wanted,requestId:crypto.randomUUID(),command:{action,...fields}};
      const result=direct?
        await directRequest('manual_command',{body,stop:['gate_stop','disarm'].includes(action)}):
        await request('pi_command',{body});
      if(wanted!==device())return;
      if(direct){
        acceptDirect(result.status);
        const elapsed=Math.round(performance.now()-started);
        const measured=Number.isFinite(result.piStartMs)?' · Pi output '+result.piStartMs+' ms':'';
        message((result.command.state==='dispatched'?'Servo command started':'Command '+result.command.state)+
          measured+' · response '+elapsed+' ms'+(result.detail?' · '+result.detail:''));
        render(snapshot||{events:[],commands:[]});
      }else{message('Command '+result.command.state+'. Check the result below.');poll();}
    }catch(error){message(error.message+' No automatic retry.',true);}
    finally{if(motion)movementRequestBusy=false;if(snapshot)render(snapshot);}
  }
  content.querySelectorAll('[data-pi-command]').forEach(b=>b.addEventListener('click',()=>command(b.dataset.piCommand)));
  byId('manualDoorToggleBtn')?.addEventListener('click',()=>{if(piMode()&&!byId('manualDoorToggleBtn').disabled)command(gatePosition(snapshot?.status?.gate)==='open'?'gate_close':'gate_open');});
  byId('piBrowsePhotos').addEventListener('click',()=>byId('openCaptureGalleryBtn')?.click());
  byId('piSetup').addEventListener('click',async()=>{try{await request('pi_setup',{body:{}});message('Hardware tables ready. Pair the Pi next.');await poll();}catch(e){message(e.message,true);}});
  async function pair(action){try{const result=await request(action,{body:{deviceId:device()}});byId('piPairingKey').value=result.deviceToken;byId('piPairingKey').hidden=false;byId('piCopyKey').hidden=false;message('Pairing key created. Copy it into configure_agent.py on the Pi. It is shown only in this response.');await poll();}catch(e){message(e.message,true);}}
  byId('piPair').addEventListener('click',()=>pair('pi_pair'));byId('piRotate').addEventListener('click',()=>pair('pi_rotate'));
  byId('piCopyKey').addEventListener('click',async()=>{try{await navigator.clipboard.writeText(byId('piPairingKey').value);message('Pairing key copied.');}catch{byId('piPairingKey').select();message('Select and copy the pairing key manually.');}});
  deviceInput.addEventListener('change',()=>{localStorage.setItem('finderPawsHardwareDevice',device());snapshot=null;directStatus=null;directSeen=0;sensorSignature='';lastGalleryId=null;stopPreview();poll();});
  source.addEventListener('change',sourceChanged);
  const websiteRoot=new URL('../',location.href);
  byId('piSetupHint').textContent=`Website root: ${websiteRoot.href}. For the reverse SSH tunnel, configure the Pi with http://127.0.0.1:8766${websiteRoot.pathname.replace(/\/$/,'')}. Forward to this website's port (${location.port||'80'}).`;
  sourceChanged();poll();pollDirect();setInterval(poll,500);setInterval(pollDirect,100);
});
