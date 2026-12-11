import 'dart:io';
import 'dart:typed_data';

import 'package:open_filex/open_filex.dart';
import 'package:path_provider/path_provider.dart';

Future<void> save(Uint8List bytes, String filename, String mime) async {
  final dir = await getApplicationDocumentsDirectory();
  final f = File(
    '${dir.path}/${filename.replaceAll(RegExp(r'[^\w.\-]'), '_')}',
  );
  await f.writeAsBytes(bytes, flush: true);
  await OpenFilex.open(f.path, type: mime);
}
