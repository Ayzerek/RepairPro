import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:repairpro_mobile/request.dart';
import 'package:repairpro_mobile/store.dart';
import 'package:shared_preferences_platform_interface/in_memory_shared_preferences_async.dart';
import 'package:shared_preferences_platform_interface/shared_preferences_async_platform_interface.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUp(() {
    SharedPreferencesAsyncPlatform.instance =
        InMemorySharedPreferencesAsync.empty();
  });

  test('device and description enforce trimmed Unicode length boundaries', () {
    expect(validateDevice(' '), isNotNull);
    expect(validateDevice(' А '), isNotNull);
    expect(validateDevice(' 💻А '), isNull);
    expect(validateDevice('ө' * 150), isNull);
    expect(validateDevice('ө' * 151), isNotNull);
    expect(validateProblem(' ақау '), isNotNull);
    expect(validateProblem('Жұмыс істемейді'), isNull);
    expect(validateProblem('а' * 1000), isNull);
    expect(validateProblem('а' * 1001), isNotNull);
  });

  test('appointment date accepts today, future and unchanged past bookings',
      () {
    final now = DateTime(2026, 11, 27, 16);
    final yesterday = DateTime(2026, 11, 26);
    expect(validateDate(null, now: now), isNotNull);
    expect(validateDate(yesterday, now: now), isNotNull);
    expect(validateDate(dayOf(now), now: now), isNull);
    expect(validateDate(DateTime(2027), now: now), isNull);
    expect(validateDate(yesterday, original: yesterday, now: now), isNull);
    expect(validateDate(null, editing: true, now: now), isNull);
    expect(validateDate(null, editing: true, original: yesterday, now: now),
        isNotNull);
  });

  test(
      'server address rejects insecure nonlocal hosts and embedded credentials',
      () {
    expect(RepairStore.serverAddress('https://repair.example/mobile_api.php'),
        isNotNull);
    expect(RepairStore.serverAddress('http://10.0.2.2:8080/mobile_api.php'),
        isNotNull);
    for (final url in [
      'repair.example',
      'http://repair.example/mobile_api.php',
      'https://user:pass@repair.example/',
      'https://repair.example/?secret=1',
      'ftp://localhost/'
    ]) {
      expect(RepairStore.serverAddress(url), isNull, reason: url);
    }
  });

  test(
      'edits and deletions persist after restart and deleted IDs are never reused',
      () async {
    final when = DateTime.now().add(const Duration(days: 1));
    final original = RepairStore();
    await original.load();
    await original.save('Dell', 'Диск оқылмайды.', when);
    await original.save('Acer', 'Батырма басылмайды.', when, id: 104);
    original.dispose();
    final reopened = RepairStore();
    await reopened.load();
    expect(reopened.requests.singleWhere((r) => r.id == 104).device, 'Acer');
    await reopened.remove(104);
    reopened.dispose();
    final afterDelete = RepairStore();
    addTearDown(afterDelete.dispose);
    await afterDelete.load();
    expect(afterDelete.requests.where((r) => r.id == 104), isEmpty);
    await afterDelete.save('Dell', 'Диск оқылмайды.', when);
    expect(afterDelete.requests.where((r) => r.id == 105).length, 1);
  });

  test(
      'non-new and absent requests reject edits without modifying demo records',
      () async {
    final store = RepairStore();
    addTearDown(store.dispose);
    await store.load();
    final snapshot = jsonEncode(store.requests.map((r) => r.toJson()).toList());
    for (final id in [101, 102, 999]) {
      await expectLater(store.remove(id), throwsA(isA<StoreError>()));
      await expectLater(
          store.save('Acer', 'Ақау шықты.', DateTime.now(), id: id),
          throwsA(isA<StoreError>()));
    }
    expect(
        jsonEncode(store.requests.map((r) => r.toJson()).toList()), snapshot);
    expect(store.busy, isFalse);
  });

  test(
      'live session sends only its cookie on refresh and abandons an expired session',
      () async {
    final actions = <String>[];
    final live = {
      'id': 900,
      'device': 'Сервердегі құрылғы',
      'problem': 'Тексеру қажет.',
      'status': 'Жаңа',
      'created_at': '2026-11-01 10:30:00',
      'bring_date': null,
      'agreed_price': 1000
    };
    final client = MockClient((request) async {
      final body =
          jsonDecode(utf8.decode(request.bodyBytes)) as Map<String, dynamic>;
      final action = body['action'] as String;
      actions.add(action);
      if (action == 'login') {
        expect(request.headers['cookie'], isNull);
        expect(body['email'], 'client@example.invalid');
        return http.Response.bytes(
            utf8.encode(jsonEncode({
              'ok': true,
              'name': 'Клиент',
              'requests': [live]
            })),
            200,
            headers: {
              'set-cookie':
                  'PHPSESSID=session-fixture; Path=/; HttpOnly; SameSite=Strict'
            });
      }
      expect(request.headers['cookie'], 'PHPSESSID=session-fixture');
      expect(body.keys, ['action']);
      return http.Response.bytes(
          utf8.encode(jsonEncode({'ok': false, 'error': 'Қайта кіріңіз.'})),
          401);
    });
    final store = RepairStore(client: client);
    addTearDown(store.dispose);
    await store.load();
    await store.login('https://repair.example/mobile_api.php',
        ' client@example.invalid ', 'test');
    expect(store.online, isTrue);
    expect(store.clientName, 'Клиент');
    expect(store.requests.single.id, 900);
    expect(store.requests.single.price, 1000.0);
    await expectLater(
        store.refresh(),
        throwsA(isA<StoreError>()
            .having((e) => e.message, 'message', 'Қайта кіріңіз.')));
    expect(actions, ['login', 'list']);
    expect(store.online, isFalse);
    expect(store.clientName, isNull);
    expect(store.requests.map((r) => r.id), unorderedEquals([101, 102, 103]));
  });

  test(
      'Apache session rotation uses the final PHP session ID on the next POST',
      () async {
    final client = MockClient((request) async {
      final login = jsonDecode(request.body)['action'] == 'login';
      if (!login) expect(request.headers['cookie'], 'PHPSESSID=new-id');
      return http.Response('{"ok":true,"name":"QA","requests":[]}', 200,
          headers: login
              ? {'set-cookie': 'PHPSESSID=old-id; Path=/; Secure, '
                    'PHPSESSID=new-id; Path=/; Secure, '
                    'other=ignored; Expires=Thu, 01 Jan 2037 00:00:00 GMT'}
              : {});
    });
    final store = RepairStore(client: client);
    addTearDown(store.dispose);
    await store.load();
    await store.login('https://repair.example/mobile_api.php', 'qa', 'test');
    await store.refresh();
    expect(store.online, isTrue);
  });

  test(
      'legacy undated ticket can be updated remotely while retaining its null date',
      () async {
    final fixture = {
      'id': 9,
      'device': 'Epson',
      'problem': 'Басып шығармайды.',
      'status': 'Жаңа',
      'created_at': '2021-11-01 10:30:00',
      'bring_date': null,
      'agreed_price': 0
    };
    final actions = <String>[];
    final client = MockClient((request) async {
      final body =
          jsonDecode(utf8.decode(request.bodyBytes)) as Map<String, dynamic>;
      actions.add(body['action'] as String);
      if (body['action'] == 'update') {
        expect(body['id'], 9);
        expect(body.containsKey('bring_date'), isTrue);
        expect(body['bring_date'], isNull);
        expect(request.headers['cookie'], 'PHPSESSID=test-id');
        fixture['problem'] = body['problem'];
      }
      return http.Response.bytes(
          utf8.encode(jsonEncode({
            'ok': true,
            'name': 'Клиент',
            'requests': [fixture]
          })),
          200,
          headers: body['action'] == 'login'
              ? {'set-cookie': 'PHPSESSID=test-id; HttpOnly'}
              : {});
    });
    final store = RepairStore(client: client);
    addTearDown(store.dispose);
    await store.load();
    await store.login('https://repair.example/mobile_api.php',
        'client@example.invalid', 'test');
    await store.save('Epson', 'Қағазы кептеледі.', null, id: 9);
    expect(actions, ['login', 'update']);
    expect(store.requests.single.bringDate, isNull);
    expect(store.requests.single.problem, 'Қағазы кептеледі.');
  });
}
