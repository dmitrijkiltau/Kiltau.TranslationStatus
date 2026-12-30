// The Neos backend sets no viewport, so phones would show the module as a shrunken desktop page.
if (!document.querySelector('meta[name="viewport"]')) {
	const viewport = document.createElement("meta");
	viewport.name = "viewport";
	viewport.content = "width=device-width, initial-scale=1";
	document.head.append(viewport);
}

// htmx loads the details on the first click, every click shows or hides them.
document.addEventListener("click", ({ target }) => {
	const toggle = target.closest("button.translation-toggle");
	const details = toggle && document.getElementById(toggle.getAttribute("aria-controls"));
	if (!details) {
		return;
	}
	details.hidden = !details.hidden;
	toggle.setAttribute("aria-expanded", String(!details.hidden));
});

// on narrow screens the sidebar is only shown on request
document.addEventListener("click", ({ target }) => {
	const toggle = target.closest(".translation-sidebar-toggle");
	const sidebar = toggle && document.getElementById(toggle.getAttribute("aria-controls"));
	if (!sidebar) {
		return;
	}
	toggle.setAttribute("aria-expanded", String(sidebar.classList.toggle("translation-sidebar--open")));
});

// Once the session has expired, a background request is redirected to the login page, which htmx would paste into the
// module without its styles. Loading the whole page again shows the login page as it should look.
document.addEventListener("htmx:beforeSwap", (event) => {
	if (/\/neos\/login(\?|$)/.test(event.detail.xhr.responseURL)) {
		event.detail.shouldSwap = false;
		window.location.reload();
	}
});
