import 'package:shelf_app/src/model.dart';
import 'dart:io';

abstract class Repo {
  Item find(String name);
}

class MemoryRepo implements Repo {
  Item find(String name) => Item(name);
  void _forget() {}
}
