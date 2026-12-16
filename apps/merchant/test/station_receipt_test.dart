import 'dart:convert';
import 'dart:typed_data';

import 'package:donigo_pro/core/api.dart';
import 'package:donigo_pro/core/files.dart';
import 'package:donigo_pro/core/session.dart';
import 'package:donigo_pro/core/session_store.dart';
import 'package:donigo_pro/router.dart';
import 'package:donigo_pro/screens/requests.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:material_ui/material_ui.dart';
import 'package:share_plus/share_plus.dart';

/// Envoi en gare, phase 2 sans SMS : reçu partagé par le téléphone, récupération signalée par l'expéditeur, gares favorites.
void main() {
  // PNG 1×1
  final png = Uint8List.fromList(base64Decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));

  test('texte partagé : compagnie, ville, numéro du reçu', () {
    final t = stationShareText({'company': 'UTB', 'city': 'Bouaké', 'ticket': 'B-12'}, 'LIV-1');
    expect(t, contains('Compagnie : UTB'));
    expect(t, contains('Destination : Bouaké'));
    expect(t, contains('N° du reçu : B-12'));
  });

  testWidgets('dépôt en gare : partager le reçu puis colis récupéré', (t) async {
    t.view.physicalSize = const Size(1080, 6000);
    t.view.devicePixelRatio = 2.75;
    addTearDown(t.view.reset);
    FlutterSecureStorage.setMockInitialValues({});
    String? picked;
    final posts = <String>[];
    Map detail() => {
      'id': 'R1',
      'reference': 'DEM-1',
      'status': 'matched',
      'mode': 'now',
      'proposed_price_xof': 2000,
      'agreed_price_xof': 2000,
      'payment_mode': 'cash_pickup',
      'pickup': {'label': 'Riviera', 'commune': 'Cocody', 'lat': 5.36, 'lng': -3.99},
      'dropoff': {'label': 'Gare', 'commune': 'Adjamé', 'recipient': 'Abdou', 'phone': '+2250546294698', 'lat': 5.37, 'lng': -4.02},
      'parcel': {'description': 'Carton', 'size': 'small'},
      'content': {},
      'counters': [],
      'station': {
        'company': 'UTB',
        'city': 'Bouaké',
        'fare_xof': 3000,
        'fare_initial_xof': 3000,
        'paid_xof': 3000,
        'ticket': 'B-12',
        'deposited_at': '2026-12-15T10:00:00Z',
        'picked_up_at': picked,
        'pending': null,
        'extra_due_xof': 0,
        'change_due_xof': 0,
      },
      'shipment': {'id': 'S1', 'reference': 'LIV-1', 'status': 'DELIVERED', 'payment_status': 'paid', 'delivered_at': '2026-12-15T10:00:00Z', 'events': []},
      'after_sale': {
        'proofs': [
          {'id': 'P1', 'stage': 'delivery', 'type': 'station_receipt', 'has_file': true},
        ],
        'can_review': false,
        'receipt_available': false,
        'chat': {'available': false, 'unread': 0},
        'can_claim': false,
        'can_cancel': false,
      },
      'created_at': '2026-12-15T09:00:00Z',
    };
    final api = Api(
      base: 'http://api.test',
      client: MockClient((r) async {
        if (r.method == 'POST') {
          posts.add(r.url.path);
          if (r.url.path.endsWith('/station-picked-up')) picked = '2026-12-15T12:00:00Z';
        }
        if (r.url.path.endsWith('/proofs/P1')) return http.Response.bytes(png, 200, headers: {'content-type': 'image/png'});
        if (r.url.path.endsWith('/geo/config')) return http.Response('{"data":{"available":false}}', 200, headers: {'content-type': 'application/json'});
        return http.Response(jsonEncode({'data': detail()}), 200, headers: {'content-type': 'application/json'});
      }),
    );
    ShareParams? shared;
    shareSheet = (p) async => shared = p;
    final s = Session(api, storage: SessionStore('r'));
    await t.pumpWidget(
      SessionScope(
        session: s,
        child: const MaterialApp(home: RequestScreen(id: 'R1')),
      ),
    );
    for (var i = 0; i < 8; i++) {
      await t.pump(const Duration(milliseconds: 50));
    }
    expect(find.text('Colis déposé en gare'), findsWidgets);
    await t.ensureVisible(find.byKey(const Key('share-receipt')));
    await t.tap(find.byKey(const Key('share-receipt')));
    await t.runAsync(() => Future.delayed(const Duration(milliseconds: 100)));
    await t.pump();
    expect(shared, isNotNull);
    expect(shared!.text, contains('N° du reçu : B-12'));
    expect(shared!.files!.single.mimeType, 'image/png');
    expect(shared!.fileNameOverrides, ['recu-LIV-1.png']);

    // téléchargement du reçu sur le téléphone
    String? savedName;
    saveToDevice = (b, n, m) async {
      savedName = n;
      return true;
    };
    await t.ensureVisible(find.byKey(const Key('download-receipt')));
    await t.tap(find.byKey(const Key('download-receipt')));
    await t.runAsync(() => Future.delayed(const Duration(milliseconds: 100)));
    await t.pump();
    expect(savedName, 'recu-LIV-1.png');
    expect(find.text('Reçu enregistré sur le téléphone.'), findsOneWidget);
    await t.pump(const Duration(seconds: 5));

    await t.ensureVisible(find.byKey(const Key('picked-up')));
    await t.tap(find.byKey(const Key('picked-up')));
    await t.pumpAndSettle();
    await t.tap(find.text('Confirmer'));
    for (var i = 0; i < 8; i++) {
      await t.pump(const Duration(milliseconds: 50));
    }
    expect(posts.last, endsWith('/sender/requests/R1/station-picked-up'));
    expect(find.byKey(const Key('picked-up')), findsNothing);
    expect(find.text('Récupéré'), findsOneWidget);
  });
}
