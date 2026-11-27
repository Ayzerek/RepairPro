import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:repairpro_mobile/store.dart';
import 'package:shared_preferences_platform_interface/in_memory_shared_preferences_async.dart';
import 'package:shared_preferences_platform_interface/shared_preferences_async_platform_interface.dart';

// Run via check_api_windows.py --flutter ... against its disposable database.
void main() {
  test('native Dart client session and CRUD against the running PHP API',
      () async {
    final endpoint = Platform.environment['REPAIRPRO_TEST_ENDPOINT']!;
    final email = Platform.environment['REPAIRPRO_TEST_EMAIL']!;
    final password = Platform.environment['REPAIRPRO_TEST_PASSWORD']!;
    SharedPreferencesAsyncPlatform.instance =
        InMemorySharedPreferencesAsync.empty();
    final store = RepairStore();
    addTearDown(store.dispose);
    await store.load();
    await store.login(endpoint, email, password);
    expect(store.online, isTrue);
    expect(store.clientName, 'Клиент 1');
    expect(store.requests.map((r) => r.id), unorderedEquals([1, 2, 4]));

    await store.refresh();
    final when = DateTime.now().add(const Duration(days: 2));
    await store.save(
        'Native Dart fixture', 'Тексеру үшін қосылған өтінім.', when);
    final ticket =
        store.requests.singleWhere((r) => r.device == 'Native Dart fixture');
    expect(ticket.editable, isTrue);
    expect(ticket.bringDate!.day, when.day);
    await store.save(ticket.device, 'Жаңартылған сипаттама.', when,
        id: ticket.id);
    await store.refresh();
    expect(store.requests.singleWhere((r) => r.id == ticket.id).problem,
        'Жаңартылған сипаттама.');

    await store.remove(ticket.id);
    await store.refresh();
    expect(store.requests.map((r) => r.id), unorderedEquals([1, 2, 4]));
    await store.logout();
    expect(store.online, isFalse);
    expect(store.clientName, isNull);
    expect(store.requests.map((r) => r.id), unorderedEquals([101, 102, 103]));
  });
}
