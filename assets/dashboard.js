/* DuneHost Image overview report. Markup is provided via wp_localize_script(). */
(function() {
	var w=document.querySelector('.wrap');
	if(!w||document.getElementById('dune-image-dashboard-report'))return;
	var box=document.createElement('div');
	box.innerHTML=(window.duneHostImageDashboard|| {
	}).html||'';
	var el=box.firstElementChild;
	var head=w.querySelector('.dio-brand-head');
	if(head&&head.parentNode)head.parentNode.insertBefore(el,head.nextSibling);
	else{var h=w.querySelector('h1');if(h&&h.nextSibling)h.parentNode.insertBefore(el,h.nextSibling.nextSibling);else w.appendChild(el);}
})();
