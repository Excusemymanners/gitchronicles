require_relative 'item'
require 'json'

module Shop
  class Cart < Base
    include Enumerable

    def add(name)
      Item.new(name)
    end

    private

    def forget; end
  end
end
