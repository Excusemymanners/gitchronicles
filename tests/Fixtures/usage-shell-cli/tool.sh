#!/usr/bin/env bash

tool() {
  local COMMAND="$1"
  case "$COMMAND" in
    'help' | '--help')
      echo "usage: tool install|use"
      ;;
    'install' | 'i')
      echo "installing $2"
      ;;
    'use')
      echo "using $2"
      ;;
  esac
}
