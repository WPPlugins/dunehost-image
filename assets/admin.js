/* DuneHost Image admin scripts. Data is provided via wp_localize_script() as duneHostImage. */
(function () {
	'use strict';
(function() {
	const t=(k)=>duneHostImage.i18n[k]||k;
	const toggle=document.getElementById('dio-advanced-toggle'),
	wrap=document.querySelector('.dio-wrap');
	if(!toggle||!wrap)return;
	toggle.setAttribute('aria-expanded','false');
	toggle.addEventListener('click',function() {
		const open=wrap.classList.toggle('dio-show-advanced');
		toggle.textContent=open?t('Hide Advanced Tools'):t('Advanced Tools');
		toggle.setAttribute('aria-expanded',open?'true':'false');
	});
})();
(function() {
	const ajaxUrl=duneHostImage.ajaxUrl,
	nonce=duneHostImage.nonce,
	scan=document.getElementById('dio-scan'),
	start=document.getElementById('dio-start'),
	summary=document.getElementById('dio-summary'),
	wrap=document.getElementById('dio-progress-wrap'),
	bar=document.getElementById('dio-progress-bar'),
	text=document.getElementById('dio-progress-text'),
	results=document.getElementById('dio-results'),
	logWrap=document.getElementById('dio-log-wrap'),
	log=document.getElementById('dio-log'),
	deepScan=document.getElementById('dio-deep-scan'),
	deepSummary=document.getElementById('dio-deep-summary'),
	deepTable=document.getElementById('dio-deep-table'),
	deepBody=document.getElementById('dio-deep-body'),
	liveScan=document.getElementById('dio-live-scan'),
	liveStart=document.getElementById('dio-live-start'),
	liveSummary=document.getElementById('dio-live-summary'),
	liveWrap=document.getElementById('dio-live-progress-wrap'),
	liveBar=document.getElementById('dio-live-progress-bar'),
	liveText=document.getElementById('dio-live-progress-text'),
	liveResults=document.getElementById('dio-live-results'),
	liveLogWrap=document.getElementById('dio-live-log-wrap'),
	liveLog=document.getElementById('dio-live-log'),
	fsScan=document.getElementById('dio-fs-scan'),
	fsSummary=document.getElementById('dio-fs-summary'),
	fsTable=document.getElementById('dio-fs-table'),
	fsBody=document.getElementById('dio-fs-body'),
	themeLoad=document.getElementById('dio-theme-load'),
	themeStart=document.getElementById('dio-theme-start'),
	themeSummary=document.getElementById('dio-theme-summary'),
	themeWrap=document.getElementById('dio-theme-progress-wrap'),
	themeBar=document.getElementById('dio-theme-progress-bar'),
	themeText=document.getElementById('dio-theme-progress-text'),
	themeResults=document.getElementById('dio-theme-results'),
	themeLogWrap=document.getElementById('dio-theme-log-wrap'),
	themeLog=document.getElementById('dio-theme-log'),
	reoptScan=document.getElementById('dio-reopt-scan'),
	reoptStart=document.getElementById('dio-reopt-start'),
	reoptSummary=document.getElementById('dio-reopt-summary'),
	reoptProgress=document.getElementById('dio-reopt-progress'),
	reoptBar=document.getElementById('dio-reopt-bar'),
	reoptText=document.getElementById('dio-reopt-text');
	let ids=[],
	reoptIds=[],
	liveFiles=[],
	themeFiles=[];
	const sleep=ms=>new Promise(r=>setTimeout(r,ms));
	const esc=s=>String(s??'').replace(/[&<>"']/g,c=>( {
		'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'
	}
	[c]));
	async function post(d,retries=3) {
		let last;
		for(let attempt=0; attempt<=retries; attempt++) {
			try {
				let r=await fetch(ajaxUrl, {
					method:'POST',credentials:'same-origin',cache:'no-store',headers: {
						'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8','X-Requested-With':'XMLHttpRequest'
					},body:new URLSearchParams(d)
				});
				let raw=await r.text();
				if(!r.ok)throw Error('HTTP '+r.status+(raw?' · '+raw.slice(0,140):''));
				let data;
				try {
					data=JSON.parse(raw)
				}catch(e) {
					throw Error('Invalid server response'+(raw?' · '+raw.slice(0,140):''))
				}
				return data
			}catch(e) {
				last=e;
				if(attempt<retries)await sleep(800*Math.pow(2,attempt));
			}
		}
		throw last||Error('Request failed')
	}
	if(scan) scan.onclick=async()=> {
		scan.disabled=true;
		scan.textContent=duneHostImage.i18n["Scanning…"];
		try {
			let r=await post( {
				action:'dunehost_image_scan_library',nonce
			});
			if(!r.success)throw Error(r.data?.message||duneHostImage.i18n["Scan failed"]);
			ids=r.data.ids||[];
			summary.innerHTML=r.data.count?'<strong>'+r.data.count+'</strong> JPEG/PNG images found · Current source files total <strong>'+r.data.human_size+'</strong>.':duneHostImage.i18n["✓ All Media Library images are optimized."];
			summary.hidden=false;
			start.disabled=!ids.length
		}catch(e) {
			summary.textContent=e.message;
			summary.hidden=false
		}
		finally {
			scan.disabled=false;
			scan.textContent=duneHostImage.i18n["Scan Images"]
		}
	};
	if(reoptScan) reoptScan.onclick=async()=> {
		reoptScan.disabled=true;
		reoptScan.textContent=duneHostImage.i18n["Checking…"];
		try {
			let r=await post( {
				action:'dunehost_image_reopt_scan',nonce
			});
			if(!r.success)throw Error(r.data?.message||duneHostImage.i18n["Check failed"]);
			reoptIds=r.data.ids||[];
			reoptSummary.innerHTML=reoptIds.length?'<strong>'+reoptIds.length+'</strong> previously optimized image(s) can be rebuilt using the current settings.':duneHostImage.i18n["✓ Existing optimized images already match the current settings."];
			reoptSummary.hidden=false;
			reoptStart.disabled=!reoptIds.length
		}catch(e) {
			reoptSummary.textContent=e.message;
			reoptSummary.hidden=false
		}
		finally {
			reoptScan.disabled=false;
			reoptScan.textContent=duneHostImage.i18n["Check Images"]
		}
	};
	if(reoptStart) reoptStart.onclick=async()=> {
		if(!reoptIds.length)return;
		reoptStart.disabled=reoptScan.disabled=true;
		reoptProgress.hidden=false;
		let ok=0,
		skip=0,
		fail=0;
		for(let i=0; i<reoptIds.length; i++) {
			reoptText.textContent=duneHostImage.i18n["Re-optimizing "]+(i+1)+' of '+reoptIds.length+'…';
			try {
				let r=await post( {
					action:'dunehost_image_reopt_one',nonce,attachment_id:String(reoptIds[i])
				},3);
				if(!r.success)throw Error(r.data?.message||'Re-optimization failed');
				let st=r.data.status||'failed';
				if(st==='optimized')ok++;
				else if(st==='skipped')skip++;
				else fail++
			}catch(e) {
				fail++
			}
			reoptBar.style.width=(((i+1)/reoptIds.length)*100).toFixed(1)+'%';
			await sleep(350)
		}
		reoptText.textContent=duneHostImage.i18n["Re-optimization complete: "]+ok+' optimized, '+skip+' skipped, '+fail+' failed. Refresh to update the Image Report.';
		reoptStart.disabled=reoptScan.disabled=false
	};
	if(start) start.onclick=async()=> {
		if(!ids.length)return;
		start.disabled=scan.disabled=true;
		wrap.hidden=false;
		let c= {
			optimized:0,already:0,skipped:0,failed:0
		},saved=0,lines=[],done=0,batchSize=3;
		for(let i=0; i<ids.length; i+=batchSize) {
			let batch=ids.slice(i,i+batchSize);
			text.textContent=duneHostImage.i18n["Optimizing images "]+(i+1)+'–'+Math.min(i+batch.length,ids.length)+' of '+ids.length+'…';
			try {
				let payload= {
					action:'dunehost_image_optimize_batch',nonce
				};
				batch.forEach((id,n)=>payload['attachment_ids['+n+']']=String(id));
				let r=await post(payload,4);
				if(!r.success)throw Error(r.data?.message||'Batch request failed');
				let rr=(r.data&&r.data.results)||[];
				for(let j=0; j<batch.length; j++) {
					let d=rr[j]|| {
						id:batch[j],status:'failed',message:'No result returned.'
					},st=d.status||'failed';
					c[st]=(c[st]||0)+1;
					saved+=Number(d.saved||0);
					lines.push('#'+(d.id||batch[j])+' ['+st.toUpperCase()+'] '+(d.message||''));
					done++;
				}
			}catch(e) {
				for(let id of batch) {
					c.failed++;
					lines.push('#'+id+' [FAILED] '+e.message);
					done++;
				}
			}
			bar.style.width=((done/ids.length)*100).toFixed(1)+'%';
			await sleep(350)
		}
		results.innerHTML='<span class="dio-pill ok">Optimized: <strong>'+c.optimized+'</strong></span><span class="dio-pill">Already optimized: <strong>'+c.already+'</strong></span><span class="dio-pill">Skipped: <strong>'+c.skipped+'</strong></span><span class="dio-pill bad">Failed: <strong>'+c.failed+'</strong></span><span class="dio-pill">Saved: <strong>'+formatBytes(saved)+'</strong></span>';
		text.textContent=duneHostImage.i18n["Optimization complete: "]+ids.length+' images scanned.';
		log.textContent=lines.join('\n');
		logWrap.hidden=false;
		start.disabled=scan.disabled=false
	};
	function formatBytes(n) {
		if(!n)return'0 B';
		let u=['B','KB','MB','GB'],
		i=Math.min(Math.floor(Math.log(n)/Math.log(1024)),3);
		return(n/Math.pow(1024,i)).toFixed(i?2:0)+' '+u[i]
	}
})();
(function() {
	const p=document.getElementById('dio-quality-preset'),
	a=document.getElementById('dio-avif-quality'),
	w=document.getElementById('dio-webp-quality'),
	c=document.getElementById('dio-custom-quality');
	if(!p||!a||!w||!c)return;
	const presets= {
		balanced:[70,82],high:[82,92],smaller:[58,72]
	};
	function detect() {
		let av=+a.value,
		wp=+w.value,
		found='custom';
		Object.keys(presets).forEach(k=> {
			if(presets[k][0]===av&&presets[k][1]===wp)found=k
		});
		p.value=found;
		c.style.display=found==='custom'?'block':'none'
	}
	p.addEventListener('change',()=> {
		if(presets[p.value]) {
			a.value=presets[p.value][0];
			w.value=presets[p.value][1];
			c.style.display='none'
		}else c.style.display='block'
	});
	a.addEventListener('input',()=>p.value='custom');
	w.addEventListener('input',()=>p.value='custom');
	detect()
})();
})();
