// https://matomo.org/blog/2017/02/complete-guide-tracking-websites-web-apps-multiple-piwiks-easily-efficiently/
// https://matomo.org/faq/how-to/how-do-i-send-tracking-requests-to-two-or-more-matomo-servers/

var _paq = window._paq || [];

function supportWpEmbedTrackingCode()
{
	// Another Matomo tracker is already active: add ours to the same queue.
	if (window.Matomo || window.Piwik)
	{
		_paq.push(['addTracker', supportWpMatomo.hostTrimmed+'/matomo.php', supportWpMatomo.matomoId]);

		// Safe to reapply; do not call trackPageView() again to avoid double-counting.
		_paq.push(['enableHeartBeatTimer']);
		_paq.push(['enableLinkTracking']);
		return;
	}

	_paq.push(['setTrackerUrl', supportWpMatomo.hostTrimmed+'/matomo.php']);
	_paq.push(['setSiteId', supportWpMatomo.matomoId]);
	_paq.push(['enableHeartBeatTimer']);
	_paq.push(['trackPageView']);
	_paq.push(['enableLinkTracking']);

	var d=document, g=d.createElement('script'), s=d.getElementsByTagName('script')[0]; g.type='text/javascript';
	g.defer=true; g.async=true; g.src=supportWpMatomo.hostTrimmed+'/matomo.js'; s.parentNode.insertBefore(g,s);
}

if(window.addEventListener)
{ 
    window.addEventListener('load', supportWpEmbedTrackingCode, false); 
}
else if (window.attachEvent)
{
	window.attachEvent('onload', supportWpEmbedTrackingCode); 
}
else
{
    supportWpEmbedTrackingCode();
}