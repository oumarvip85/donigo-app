import 'dart:typed_data';

import 'package:file_picker/file_picker.dart';

import 'api.dart';
import 'files_io.dart' if (dart.library.js_interop) 'files_web.dart' as impl;

/// Enregistre puis ouvre un document téléchargé (PDF, CSV) avec l'application du système / le navigateur.
Future<void> openDownload(Download d) => impl.save(d.bytes, d.filename, d.mime);

class Picked {
  Picked(this.name, this.bytes);
  final String name;
  final Uint8List bytes;
}

Future<Picked?> pickFile(List<String> extensions) async {
  final r = await FilePicker.pickFiles(
    type: FileType.custom,
    allowedExtensions: extensions,
  );
  if (r.isEmpty) return null;
  return Picked(r.first.name, await r.first.readAsBytes());
}
