package com.acme.app

import com.acme.model.User
import com.acme.model.*

class UserService(private val store: UserStore) : UserStore {
    override fun find(name: String): User? = store.find(name)

    fun create(name: String): User = User(name)

    private fun forget() {}
}
