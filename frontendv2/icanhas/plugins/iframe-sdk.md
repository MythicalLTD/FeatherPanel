# Plugin iframe client SDK

Plugin widgets and pages that run in an iframe can load the official client SDK from the panel:

```html
<script src="/components/_sdk/featherpanel-plugin.js"></script>
```

The same file is also available at `/api/system/plugin-sdk/featherpanel-plugin.js`. TypeScript typings ship next to this guide as `featherpanel-plugin.d.ts`.

The script is backwards compatible with existing plugins. If a page already defines `window.FeatherPanelPlugin`, the official SDK will not overwrite it.

## What it provides

```js
const fp = window.FeatherPanelPlugin;

fp.context(); // { theme, serverUuid, vdsId, webspaceUuid, userUuid, userId, username, route, area, ... }
fp.getTheme();
fp.onThemeChange((theme, tokens) => {
    // theme is "light" or "dark"; tokens are CSS variables from the host theme pack
});
fp.toast.success('Saved');
fp.toast.error('Failed');
fp.navigate('/server/' + fp.context().serverUuid + '/files');
fp.modal({ title: 'Details', component: 'Modal.html' });
const ok = await fp.confirm('Delete this item?', { title: 'Please confirm' });
fp.resize(); // usually automatic
fp.ready();
```

Context is passed as query parameters by `WidgetRenderer` (`serverUuid`, `vdsId`, `webspaceUuid`, `userUuid`, `userId`, `username`, `theme` / `__theme`, `route`, `area`). Existing plugins that already read those parameters keep working without the SDK.

## Auto-resize and confirm

The SDK reports its document height to the host with `featherpanel-resize` whenever the page size changes. The host sizes the iframe to that height so the widget does not show an inner scrollbar.

`fp.confirm()` asks the host to show a confirmation dialog and resolves to `true` or `false`.
