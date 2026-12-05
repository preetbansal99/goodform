import AppKit
import WebKit

@MainActor
final class GoodformApp: NSObject, NSApplicationDelegate, WKNavigationDelegate, WKUIDelegate, WKDownloadDelegate, NSToolbarDelegate {
    private let origin: WorkspaceOrigin
    private let window: NSWindow
    private let web: WKWebView
    private let offline = NSVisualEffectView()
    private let offlineTitle = NSTextField(labelWithString: "")
    private let offlineDetail = NSTextField(wrappingLabelWithString: "")
    private var workspaceStartup: Process?
    private var pendingReturn: URL?
    private var finishedLaunching = false

    init(origin: WorkspaceOrigin) {
        self.origin = origin

        let configuration = WKWebViewConfiguration()
        configuration.applicationNameForUserAgent = "GoodformMac/0.1"
        configuration.websiteDataStore = .default()
        web = WKWebView(frame: .zero, configuration: configuration)

        window = NSWindow(
            contentRect: NSRect(x: 0, y: 0, width: 1320, height: 880),
            styleMask: [.titled, .closable, .miniaturizable, .resizable],
            backing: .buffered,
            defer: false
        )
        super.init()
    }

    func applicationDidFinishLaunching(_ notification: Notification) {
        web.navigationDelegate = self
        web.uiDelegate = self

        let content = NSView()
        content.addSubview(web)
        content.addSubview(offline)
        for view in [web, offline] {
            view.translatesAutoresizingMaskIntoConstraints = false
            NSLayoutConstraint.activate([
                view.leadingAnchor.constraint(equalTo: content.leadingAnchor),
                view.trailingAnchor.constraint(equalTo: content.trailingAnchor),
                view.topAnchor.constraint(equalTo: content.topAnchor),
                view.bottomAnchor.constraint(equalTo: content.bottomAnchor),
            ])
        }

        configureOfflineView()
        window.contentView = content
        window.title = "Goodform"
        window.minSize = NSSize(width: 700, height: 540)
        window.tabbingMode = .disallowed
        window.isReleasedWhenClosed = false
        window.setFrameAutosaveName("GoodformWorkspace")

        let toolbar = NSToolbar(identifier: "GoodformWorkspace")
        toolbar.delegate = self
        toolbar.displayMode = .iconOnly
        window.toolbar = toolbar
        window.toolbarStyle = .unifiedCompact

        NSApp.mainMenu = makeMenus()
        window.center()
        window.makeKeyAndOrderFront(nil)
        NSApp.activate(ignoringOtherApps: true)
        finishedLaunching = true
        if let address = pendingReturn {
            pendingReturn = nil
            loadWorkspace(at: address)
        } else {
            showWorkspace()
        }
    }

    func applicationShouldHandleReopen(_ sender: NSApplication, hasVisibleWindows: Bool) -> Bool {
        window.makeKeyAndOrderFront(nil)
        return true
    }

    func application(_ application: NSApplication, open urls: [URL]) {
        guard let address = urls.compactMap(origin.workspaceReturnURL).first else { return }
        guard finishedLaunching else {
            pendingReturn = address
            return
        }

        if workspaceStartup != nil {
            pendingReturn = address
        } else {
            web.load(URLRequest(url: address))
        }
        window.makeKeyAndOrderFront(nil)
        NSApp.activate(ignoringOtherApps: true)
    }

    @objc private func showWorkspace() {
        loadWorkspace(at: origin.url)
    }

    private func loadWorkspace(at address: URL) {
        guard origin.isLocalPilot,
              let runner = Bundle.main.url(forResource: "start-pilot", withExtension: "sh"),
              let project = Bundle.main.object(forInfoDictionaryKey: "GoodformProjectDirectory") as? String else {
            web.load(URLRequest(url: address))
            return
        }

        guard workspaceStartup == nil else { return }
        showOffline(title: "Starting Goodform…", message: "Opening your local workspace.")

        let process = Process()
        process.executableURL = URL(fileURLWithPath: "/bin/bash")
        process.arguments = [runner.path, project]
        process.terminationHandler = { [weak self] finished in
            let succeeded = finished.terminationStatus == 0
            Task { @MainActor [weak self] in
                guard let self else { return }
                self.workspaceStartup = nil
                if succeeded {
                    let destination = self.pendingReturn ?? address
                    self.pendingReturn = nil
                    self.web.load(URLRequest(url: destination))
                } else {
                    self.showOffline(title: "Goodform couldn’t start", message: "Try Again to restart the local workspace.")
                }
            }
        }
        workspaceStartup = process

        do {
            try process.run()
        } catch {
            workspaceStartup = nil
            showOffline(title: "Goodform couldn’t start", message: "Try Again to restart the local workspace.")
        }
    }

    @objc private func goBack() { web.goBack() }
    @objc private func goForward() { web.goForward() }

    @objc private func reload() {
        if offline.isHidden, web.url != nil {
            web.reload()
            return
        }
        showWorkspace()
    }

    @objc private func showAbout() {
        NSApp.orderFrontStandardAboutPanel()
    }

    @objc private func showLicenses() {
        guard let url = Bundle.main.url(forResource: "LICENSE", withExtension: "md"),
              let license = try? String(contentsOf: url, encoding: .utf8) else { return }

        let alert = NSAlert()
        alert.messageText = "Open-Source Licenses"
        alert.informativeText = "Third-party software includes TryPost, licensed under GNU AGPL v3."
        let scrollView = NSScrollView(frame: NSRect(x: 0, y: 0, width: 500, height: 320))
        scrollView.hasVerticalScroller = true
        let text = NSTextView(frame: scrollView.bounds)
        text.string = license
        text.font = .monospacedSystemFont(ofSize: 11, weight: .regular)
        text.isEditable = false
        text.autoresizingMask = [.width]
        text.textContainer?.widthTracksTextView = true
        scrollView.documentView = text
        alert.accessoryView = scrollView
        alert.addButton(withTitle: "Done")
        alert.beginSheetModal(for: window)
    }

    private func configureOfflineView() {
        offline.material = .windowBackground
        offline.state = .active
        offline.isHidden = true

        offlineTitle.font = .systemFont(ofSize: 25, weight: .semibold)
        offlineTitle.alignment = .center
        offlineDetail.font = .systemFont(ofSize: 13)
        offlineDetail.textColor = .secondaryLabelColor
        offlineDetail.alignment = .center

        let retry = NSButton(title: "Try Again", target: self, action: #selector(showWorkspace))
        retry.bezelStyle = .rounded

        let stack = NSStackView(views: [offlineTitle, offlineDetail, retry])
        stack.orientation = .vertical
        stack.alignment = .centerX
        stack.spacing = 14
        stack.translatesAutoresizingMaskIntoConstraints = false
        offline.addSubview(stack)
        NSLayoutConstraint.activate([
            stack.centerXAnchor.constraint(equalTo: offline.centerXAnchor),
            stack.centerYAnchor.constraint(equalTo: offline.centerYAnchor),
            stack.leadingAnchor.constraint(greaterThanOrEqualTo: offline.leadingAnchor, constant: 24),
            stack.trailingAnchor.constraint(lessThanOrEqualTo: offline.trailingAnchor, constant: -24),
        ])
    }

    private func showOffline(title: String, message: String) {
        offlineTitle.stringValue = title
        offlineDetail.stringValue = message
        offline.isHidden = false
    }

    private func makeMenus() -> NSMenu {
        let bar = NSMenu()
        let appItem = NSMenuItem()
        let appMenu = NSMenu(title: "Goodform")
        appMenu.addItem(withTitle: "About Goodform", action: #selector(showAbout), keyEquivalent: "").target = self
        appMenu.addItem(withTitle: "Open-Source Licenses", action: #selector(showLicenses), keyEquivalent: "").target = self
        appMenu.addItem(.separator())
        appMenu.addItem(withTitle: "Hide Goodform", action: #selector(NSApplication.hide(_:)), keyEquivalent: "h")
        appMenu.addItem(withTitle: "Quit Goodform", action: #selector(NSApplication.terminate(_:)), keyEquivalent: "q")
        appItem.submenu = appMenu
        bar.addItem(appItem)

        let edit = NSMenu(title: "Edit")
        for (title, action, shortcut) in [
            ("Undo", "undo:", "z"), ("Redo", "redo:", "Z"),
            ("Cut", "cut:", "x"), ("Copy", "copy:", "c"), ("Paste", "paste:", "v"), ("Select All", "selectAll:", "a"),
        ] {
            edit.addItem(withTitle: title, action: Selector(action), keyEquivalent: shortcut)
        }
        let editItem = NSMenuItem()
        editItem.submenu = edit
        bar.addItem(editItem)

        let viewItem = NSMenuItem()
        let view = NSMenu(title: "View")
        for (title, selector, shortcut) in [
            ("Workspace Home", #selector(showWorkspace), "1"),
            ("Back", #selector(goBack), "["),
            ("Forward", #selector(goForward), "]"),
            ("Reload", #selector(reload), "r"),
        ] {
            view.addItem(withTitle: title, action: selector, keyEquivalent: shortcut).target = self
        }
        viewItem.submenu = view
        bar.addItem(viewItem)
        return bar
    }

    func toolbarAllowedItemIdentifiers(_ toolbar: NSToolbar) -> [NSToolbarItem.Identifier] {
        toolbarDefaultItemIdentifiers(toolbar)
    }

    func toolbarDefaultItemIdentifiers(_ toolbar: NSToolbar) -> [NSToolbarItem.Identifier] {
        ["Back", "Forward", "Reload"].map(NSToolbarItem.Identifier.init(rawValue:))
    }

    func toolbar(_ toolbar: NSToolbar, itemForItemIdentifier identifier: NSToolbarItem.Identifier, willBeInsertedIntoToolbar flag: Bool) -> NSToolbarItem? {
        let controls: [String: (String, Selector)] = [
            "Back": ("chevron.left", #selector(goBack)),
            "Forward": ("chevron.right", #selector(goForward)),
            "Reload": ("arrow.clockwise", #selector(reload)),
        ]
        guard let (symbol, action) = controls[identifier.rawValue] else { return nil }

        let item = NSToolbarItem(itemIdentifier: identifier)
        item.label = identifier.rawValue
        item.toolTip = item.label
        item.image = NSImage(systemSymbolName: symbol, accessibilityDescription: item.label)
        item.target = self
        item.action = action
        return item
    }

    func webView(_ webView: WKWebView, decidePolicyFor action: WKNavigationAction) async -> WKNavigationActionPolicy {
        guard let address = action.request.url else { return .cancel }

        if origin.usesSystemBrowser(address), action.request.httpMethod == "GET" {
            NSWorkspace.shared.open(address)
            return .cancel
        }

        if origin.includes(address) {
            if action.targetFrame == nil {
                webView.load(action.request)
                return .cancel
            }

            if action.shouldPerformDownload {
                return .download
            }

            return .allow
        }

        if action.navigationType == .linkActivated || action.targetFrame == nil,
           ["http", "https", "mailto"].contains(address.scheme?.lowercased() ?? "") {
            NSWorkspace.shared.open(address)
        }

        return .cancel
    }

    func webView(_ webView: WKWebView, decidePolicyFor response: WKNavigationResponse) async -> WKNavigationResponsePolicy {
        guard response.response.url.map(origin.includes) == true else { return .cancel }

        if origin.isLocalPilot, response.isForMainFrame,
           let http = response.response as? HTTPURLResponse, http.statusCode >= 500 {
            showOffline(title: "Goodform couldn’t reach the workspace", message: "Try Again to restart the local workspace.")
            return .cancel
        }

        return response.canShowMIMEType ? .allow : .download
    }

    func webView(_ webView: WKWebView, createWebViewWith configuration: WKWebViewConfiguration,
                 for action: WKNavigationAction, windowFeatures: WKWindowFeatures) -> WKWebView? {
        guard let address = action.request.url else { return nil }

        if origin.includes(address) && !origin.usesSystemBrowser(address) {
            webView.load(action.request)
        } else if ["http", "https", "mailto"].contains(address.scheme?.lowercased() ?? "") {
            NSWorkspace.shared.open(address)
        }

        return nil
    }

    func webView(_ webView: WKWebView, didFinish navigation: WKNavigation!) {
        offline.isHidden = true
    }

    func webView(_ webView: WKWebView, didFailProvisionalNavigation navigation: WKNavigation!, withError error: Error) {
        let failure = error as NSError
        if failure.domain != NSURLErrorDomain || failure.code != NSURLErrorCancelled {
            showOffline(title: "Goodform couldn’t reach the workspace", message: "Try Again to restart the local workspace.")
        }
    }

    func webView(_ webView: WKWebView, didFail navigation: WKNavigation!, withError error: Error) {
        self.webView(webView, didFailProvisionalNavigation: navigation, withError: error)
    }

    func webView(_ webView: WKWebView, runOpenPanelWith parameters: WKOpenPanelParameters, initiatedByFrame frame: WKFrameInfo) async -> [URL]? {
        guard frame.request.url.map(origin.includes) == true else { return nil }

        let panel = NSOpenPanel()
        panel.allowsMultipleSelection = parameters.allowsMultipleSelection
        panel.canChooseDirectories = parameters.allowsDirectories
        return await panel.beginSheetModal(for: window) == .OK ? panel.urls : nil
    }

    func webView(_ webView: WKWebView, navigationAction: WKNavigationAction, didBecome download: WKDownload) {
        download.delegate = self
    }

    func webView(_ webView: WKWebView, navigationResponse: WKNavigationResponse, didBecome download: WKDownload) {
        download.delegate = self
    }

    func download(_ download: WKDownload, decideDestinationUsing response: URLResponse, suggestedFilename: String) async -> URL? {
        let panel = NSSavePanel()
        panel.nameFieldStringValue = suggestedFilename
        return await panel.beginSheetModal(for: window) == .OK ? panel.url : nil
    }
}

MainActor.assumeIsolated {
    let app = NSApplication.shared
    guard let address = Bundle.main.object(forInfoDictionaryKey: "GoodformWorkspaceURL") as? String,
          let origin = WorkspaceOrigin(address) else {
        let alert = NSAlert()
        alert.messageText = "The Goodform workspace address is invalid"
        alert.informativeText = "Build Goodform with an HTTPS workspace address or a local loopback address."
        alert.runModal()
        exit(1)
    }

    let delegate = GoodformApp(origin: origin)
    app.setActivationPolicy(.regular)
    app.delegate = delegate
    withExtendedLifetime(delegate) { app.run() }
}
