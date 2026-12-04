package com.acme.model

data class User(val name: String)

interface UserStore {
    fun find(name: String): User?
}
