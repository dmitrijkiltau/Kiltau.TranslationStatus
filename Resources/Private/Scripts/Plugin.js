// Selects the content block the translation status module linked to, as a click on it would. The Neos UI can only be
// opened on a page. It takes its own packages from the running backend, so it can be built without the toolchain for UI
// plugins.
const api = window["@Neos:HostPluginAPI"];
// read before the UI changes the address
const blockId = new URLSearchParams(window.location.search).get("translationStatusBlock");

api?.["@manifest"]("Kiltau.TranslationStatus:OpenBlock", {}, (globalRegistry) => {
	if (!blockId) {
		return;
	}
	const { reduxSagaEffects, reduxSaga } = api["@vendor"]();
	const { NeosUiReduxStore, NeosUiGuestFrameDom } = api["@NeosProjectPackages"]();
	const { delay, put, select } = reduxSagaEffects;

	const saga = function* () {
		// the page and its blocks arrive one after the other, there is no single event for all of it
		for (let attempt = 0; attempt < 150; attempt++) {
			// redux-saga 0.x has delay as a helper, 1.x as an effect
			yield delay ? delay(200) : reduxSaga.delay(200);
			const nodes = yield select((state) => state?.cr?.nodes?.byContextPath);
			const node = Object.values(nodes || {}).find((node) => node?.identifier === blockId && node.isFullyLoaded);
			const element = node && NeosUiGuestFrameDom.getGuestFrameDocument()
				?.querySelector(`[data-__neos-node-contextpath="${CSS.escape(node.contextPath)}"]`);
			if (element) {
				yield put(NeosUiReduxStore.actions.CR.Nodes.focus(node.contextPath, element.getAttribute("data-__neos-fusion-path")));
				yield put(NeosUiReduxStore.actions.UI.ContentCanvas.requestScrollIntoView(true));
				return;
			}
		}
	};

	globalRegistry.get("sagas").set("Kiltau.TranslationStatus/openBlock", { saga });
});
