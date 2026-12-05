import Foundation

enum DemoChannel: String, CaseIterable, Codable, Identifiable {
    case instagram = "Instagram"
    case youtube = "YouTube"
    case threads = "Threads"

    var id: String { rawValue }

    var sampleViews: Int {
        switch self {
        case .instagram: return 12_480
        case .youtube: return 8_320
        case .threads: return 2_160
        }
    }

    var samplePosts: Int {
        switch self {
        case .instagram: return 8
        case .youtube: return 6
        case .threads: return 4
        }
    }
}

struct DemoPost: Codable, Identifiable {
    enum Status: String, Codable {
        case draft = "Draft"
        case review = "Needs review"
        case approved = "Approved"
        case scheduled = "Test scheduled"
        case published = "Test published"
    }

    private(set) var id = UUID()
    var channel: DemoChannel
    var text: String
    private(set) var revision = 1
    private(set) var approvedRevision: Int?
    private(set) var status = Status.draft
    private(set) var scheduledAt: Date?

    var isReviewed: Bool { approvedRevision == revision }

    mutating func edit(_ text: String, channel: DemoChannel) {
        guard status != .published, self.text != text || self.channel != channel else { return }
        self.text = text
        self.channel = channel
        revision += 1
        approvedRevision = nil
        scheduledAt = nil
        status = .draft
    }

    mutating func requestReview() {
        guard status == .draft, !text.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty else { return }
        status = .review
    }

    @discardableResult mutating func approve(revision expected: Int, checksComplete: Bool) -> Bool {
        guard status == .review, expected == revision, checksComplete else { return false }
        approvedRevision = expected
        status = .approved
        return true
    }

    @discardableResult mutating func schedule(at date: Date, now: Date = .now) -> Bool {
        guard status == .approved, isReviewed, date > now else { return false }
        scheduledAt = date
        status = .scheduled
        return true
    }

    @discardableResult mutating func publish(now: Date = .now) -> Bool {
        guard isReviewed else { return false }
        if status == .scheduled {
            guard let scheduledAt, scheduledAt <= now else { return false }
        } else if status != .approved {
            return false
        }
        scheduledAt = nil
        status = .published
        return true
    }

    private enum CodingKeys: String, CodingKey {
        case id, channel, text, revision, approvedRevision, status, scheduledAt
    }
}

struct OfflineWorkspace: Codable, Identifiable {
    var id = UUID()
    var displayName: String
    var name: String
    var channels: [DemoChannel] = []
    var posts: [DemoPost] = []
    var journal: [UUID: String] = [:]

    var sampleViews: Int { channels.reduce(0) { $0 + $1.sampleViews } }
    var samplePosts: Int { channels.reduce(0) { $0 + $1.samplePosts } }

    mutating func connect(_ channel: DemoChannel) {
        guard !channels.contains(channel) else { return }
        channels.append(channel)
    }
}

struct OfflineAccounts: Codable {
    var workspaces: [OfflineWorkspace] = []
    var activeID: UUID?

    var active: OfflineWorkspace? { workspaces.first { $0.id == activeID } }

    mutating func create(displayName: String, name: String) {
        let workspace = OfflineWorkspace(displayName: displayName, name: name)
        workspaces.append(workspace)
        activeID = workspace.id
    }

    mutating func changeActive(_ change: (inout OfflineWorkspace) -> Void) {
        guard let index = workspaces.firstIndex(where: { $0.id == activeID }) else { return }
        change(&workspaces[index])
    }
}

struct OfflineWorkspaceFile {
    let url: URL

    static func applicationSupport() -> Self {
        let directory = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]
        return Self(url: directory.appendingPathComponent("studio.goodform.desktop.test", isDirectory: true)
            .appendingPathComponent("workspaces.json"))
    }

    func load() throws -> OfflineAccounts {
        let data: Data
        do {
            data = try Data(contentsOf: url)
        } catch let error as CocoaError where error.code == .fileReadNoSuchFile {
            return OfflineAccounts()
        }
        return try JSONDecoder().decode(OfflineAccounts.self, from: data)
    }

    func save(_ accounts: OfflineAccounts) throws {
        try FileManager.default.createDirectory(at: url.deletingLastPathComponent(), withIntermediateDirectories: true)
        try JSONEncoder().encode(accounts).write(to: url, options: .atomic)
    }
}
