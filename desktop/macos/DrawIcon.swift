import AppKit

let arguments = CommandLine.arguments
guard arguments.count >= 3, let mark = NSImage(contentsOfFile: arguments[1]) else {
    fatalError("Usage: DrawIcon.swift path/to/mark.svg path/to/Goodform.icns [public directory]")
}

func png(width: Int, height: Int, draw: () -> Void) -> Data {
    let bitmap = NSBitmapImageRep(
        bitmapDataPlanes: nil, pixelsWide: width, pixelsHigh: height, bitsPerSample: 8,
        samplesPerPixel: 4, hasAlpha: true, isPlanar: false, colorSpaceName: .deviceRGB,
        bytesPerRow: 0, bitsPerPixel: 0
    )!
    NSGraphicsContext.saveGraphicsState()
    NSGraphicsContext.current = NSGraphicsContext(bitmapImageRep: bitmap)
    NSGraphicsContext.current?.imageInterpolation = .high
    draw()
    NSGraphicsContext.restoreGraphicsState()
    return bitmap.representation(using: .png, properties: [:])!
}

func squareIcon(size: Int, inset: CGFloat = 0) -> Data {
    png(width: size, height: size) {
        let bounds = CGRect(x: 0, y: 0, width: size, height: size)
        mark.draw(in: bounds.insetBy(dx: inset * bounds.width, dy: inset * bounds.height))
    }
}

func iconEntry(_ type: String, data: Data) -> Data {
    var entry = Data(type.utf8)
    var size = UInt32(data.count + 8).bigEndian
    withUnsafeBytes(of: &size) { entry.append(contentsOf: $0) }
    entry.append(data)
    return entry
}

var entries = Data()
for (type, size) in [("icp4", 16), ("icp5", 32), ("icp6", 64), ("ic07", 128), ("ic08", 256), ("ic09", 512), ("ic10", 1024)] {
    entries.append(iconEntry(type, data: squareIcon(size: size, inset: 0.10)))
}

try iconEntry("icns", data: entries).write(to: URL(fileURLWithPath: arguments[2]))

if arguments.count == 4 {
    let web = URL(fileURLWithPath: arguments[3], isDirectory: true)
    try squareIcon(size: 180).write(to: web.appendingPathComponent("apple-touch-icon.png"))
    let favicon = squareIcon(size: 32)
    var ico = Data([0, 0, 1, 0, 1, 0, 32, 32, 0, 0, 1, 0, 32, 0])
    var length = UInt32(favicon.count).littleEndian
    withUnsafeBytes(of: &length) { ico.append(contentsOf: $0) }
    ico.append(contentsOf: [22, 0, 0, 0])
    ico.append(favicon)
    try ico.write(to: web.appendingPathComponent("favicon.ico"))

    let emailLogo = png(width: 300, height: 72) {
        mark.draw(in: CGRect(x: 0, y: 0, width: 72, height: 72))
        let wordmark = NSMutableAttributedString(string: "goodform", attributes: [
            .font: NSFont.systemFont(ofSize: 50, weight: .bold),
            .foregroundColor: NSColor(srgbRed: 0.13, green: 0.11, blue: 0.19, alpha: 1),
            .kern: -2
        ])
        wordmark.draw(at: CGPoint(x: 85, y: (72 - wordmark.size().height) / 2))
    }
    try emailLogo.write(to: web.appendingPathComponent("images/emails/logo-header.png"))
}
