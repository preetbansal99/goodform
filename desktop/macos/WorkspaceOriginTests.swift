import Foundation

@main
struct WorkspaceOriginTests {
    static func main() {
        let local = WorkspaceOrigin("http://127.0.0.1:8946/workspace")!
        precondition(local.includes(URL(string: "http://127.0.0.1:8946/login")!))
        precondition(!local.includes(URL(string: "http://127.0.0.1:8947/login")!))
        precondition(!local.includes(URL(string: "http://localhost:8946/login")!))
        precondition(WorkspaceOrigin("http://workspace.example/workspace") == nil)
        precondition(WorkspaceOrigin("https://user@workspace.example/workspace") == nil)
        precondition(WorkspaceOrigin("file:///workspace") == nil)
        precondition(local.usesSystemBrowser(URL(string: "https://auth.openai.com/api/accounts/authorize?client_id=dynamic_agent_client")!))
        precondition(!local.usesSystemBrowser(URL(string: "https://auth.openai.com.example/api/accounts/authorize")!))
        precondition(!local.usesSystemBrowser(URL(string: "https://auth.openai.com:444/api/accounts/authorize")!))
        precondition(!local.usesSystemBrowser(URL(string: "https://auth.openai.com/api/accounts/oauth/token")!))
        precondition(local.workspaceReturnURL(URL(string: "goodform://return/chatgpt")!)?.absoluteString == "http://127.0.0.1:8946/workspace/brain")
        precondition(local.workspaceReturnURL(URL(string: "goodform://return/social")!)?.path == "/auth/goodform-desktop/social")
        precondition(local.workspaceReturnURL(URL(string: "goodform://return/chatgpt?target=anything")!) == nil)
        precondition(local.workspaceReturnURL(URL(string: "goodform://other/chatgpt")!) == nil)
        precondition(local.workspaceReturnURL(URL(string: "goodform://return/login")!) == nil)
        precondition(!local.usesSystemBrowser(URL(string: "http://127.0.0.1:8946/connect/instagram")!))
        precondition(local.usesSystemBrowser(URL(string: "https://www.instagram.com/oauth/authorize?state=0123456789abcdef&redirect_uri=http%3A%2F%2F127.0.0.1%3A8946%2Faccounts%2Finstagram%2Fcallback")!))
        precondition(!local.usesSystemBrowser(URL(string: "https://www.instagram.com/oauth/authorize?state=0123456789abcdef&redirect_uri=http%3A%2F%2F127.0.0.1%3A8946%2Flogin")!))
        let unifiedQuery = "state=0123456789abcdef&redirect_uri=https%3A%2F%2F127.0.0.1%3A8947%2Faccounts%2Finstagram%2Fcallback"
        precondition(local.usesSystemBrowser(URL(string: "https://www.facebook.com/dialog/oauth?\(unifiedQuery)")!))
        precondition(!local.usesSystemBrowser(URL(string: "https://www.facebook.com.example/dialog/oauth?\(unifiedQuery)")!))
        precondition(!local.usesSystemBrowser(URL(string: "https://www.facebook.com/other?\(unifiedQuery)")!))

        let hosted = WorkspaceOrigin("https://workspace.example/workspace")!
        precondition(hosted.includes(URL(string: "https://workspace.example:443/login")!))
        precondition(!hosted.includes(URL(string: "https://workspace.example.other/login")!))
        precondition(hosted.usesSystemBrowser(URL(string: "https://workspace.example/connect/youtube")!))
        precondition(!hosted.usesSystemBrowser(URL(string: "https://workspace.example/connect/youtube/finish")!))
        precondition(!hosted.usesSystemBrowser(URL(string: "https://other.example/connect/youtube")!))
        precondition(hosted.workspaceReturnURL(URL(string: "goodform://return/chatgpt")!) == nil)
        precondition(!hosted.usesSystemBrowser(URL(string: "https://workspace.example/settings/workspace/channels")!))
        print("Goodform workspace navigation tests passed")
    }
}
