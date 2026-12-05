import Foundation

struct WorkspaceOrigin {
    let url: URL

    init?(_ address: String) {
        guard let components = URLComponents(string: address),
              let scheme = components.scheme?.lowercased(),
              let host = components.host?.lowercased(),
              components.user == nil, components.password == nil,
              let url = components.url else {
            return nil
        }

        let loopback = ["localhost", "127.0.0.1", "::1", "[::1]"].contains(host)
        guard scheme == "https" || (scheme == "http" && loopback) else {
            return nil
        }

        self.url = url
    }

    func includes(_ address: URL) -> Bool {
        guard address.user == nil, address.password == nil else { return false }

        return address.scheme?.lowercased() == url.scheme?.lowercased()
            && address.host?.lowercased() == url.host?.lowercased()
            && port(for: address) == port(for: url)
    }

    var isLocalPilot: Bool {
        url.scheme == "http" && url.host == "127.0.0.1"
    }

    func workspaceReturnURL(_ address: URL) -> URL? {
        guard isLocalPilot,
              let link = URLComponents(url: address, resolvingAgainstBaseURL: false),
              link.scheme == "goodform", link.host == "return", link.user == nil,
              link.password == nil, link.port == nil, link.query == nil, link.fragment == nil else {
            return nil
        }

        let paths = ["/chatgpt": "/workspace/brain", "/social": "/auth/goodform-desktop/social"]
        guard let path = paths[link.percentEncodedPath],
              var destination = URLComponents(url: url, resolvingAgainstBaseURL: false) else { return nil }
        destination.path = path
        destination.query = nil
        destination.fragment = nil
        return destination.url
    }

    func usesSystemBrowser(_ address: URL) -> Bool {
        if isLocalPilot,
           address.scheme?.lowercased() == "https", address.host?.lowercased() == "auth.openai.com",
           port(for: address) == 443, address.user == nil, address.password == nil,
           address.path == "/api/accounts/authorize" {
            return true
        }

        if isLocalPilot {
            return startsLocalSocialAuthorization(address)
        }

        guard includes(address) else { return false }

        let signInPaths = [
            "/auth/google/redirect", "/auth/github/redirect",
            "/connect/linkedin", "/connect/x", "/connect/tiktok", "/connect/youtube",
            "/connect/facebook", "/connect/instagram", "/connect/instagram-facebook",
            "/connect/threads", "/connect/pinterest", "/connect/discord", "/connect/google-business",
        ]
        return signInPaths.contains(address.path)
    }

    private func startsLocalSocialAuthorization(_ address: URL) -> Bool {
        guard address.scheme?.lowercased() == "https", address.host != nil,
              address.user == nil, address.password == nil, port(for: address) == 443,
              let items = URLComponents(url: address, resolvingAgainstBaseURL: false)?.queryItems,
              items.contains(where: { $0.name == "state" && ($0.value?.count ?? 0) >= 16 }),
              let callbackValue = items.first(where: { $0.name == "redirect_uri" })?.value,
              let callback = URL(string: callbackValue),
              callback.query == nil, callback.fragment == nil else { return false }

        if callback.absoluteString == "https://127.0.0.1:8947/accounts/instagram/callback" {
            return address.host?.lowercased() == "www.facebook.com"
                && address.path == "/dialog/oauth"
        }

        guard includes(callback) else { return false }

        let providers = ["linkedin", "x", "tiktok", "youtube", "facebook", "instagram", "instagram-facebook",
                         "threads", "pinterest", "mastodon", "discord", "google-business"]
        return providers.contains { callback.path == "/accounts/\($0)/callback" }
    }

    private func port(for address: URL) -> Int {
        address.port ?? (address.scheme?.lowercased() == "https" ? 443 : 80)
    }
}
