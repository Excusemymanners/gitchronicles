import Foundation

protocol Loading {
    func load() -> Item
}

struct Item {
    let id: Int
}

final class Store: Loading {
    func load() -> Item { return Item(id: 1) }
    private func forget() {}
}
