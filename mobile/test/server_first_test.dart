import 'dart:convert';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:repairpro_mobile/main.dart';
import 'package:repairpro_mobile/store.dart';
import 'package:shared_preferences_platform_interface/in_memory_shared_preferences_async.dart';
import 'package:shared_preferences_platform_interface/shared_preferences_async_platform_interface.dart';

void main() {
  setUp(() {
    SharedPreferencesAsyncPlatform.instance =
        InMemorySharedPreferencesAsync.empty();
  });

  testWidgets('Configured release opens real login, then the server account',
      (tester) async {
    const api = 'https://service.example/mobile_api.php';
    final store = RepairStore(client: MockClient((request) async {
      expect(jsonDecode(request.body)['action'], 'login');
      return http.Response.bytes(
          utf8.encode(jsonEncode(
              {'ok': true, 'name': 'Сынақ клиенті', 'requests': []})),
          200,
          headers: {'set-cookie': 'PHPSESSID=fixture; HttpOnly'});
    }));
    addTearDown(store.dispose);
    await tester.pumpWidget(RepairApp(store: store, serverFirst: true));
    await tester.pumpAndSettle();
    expect(find.text('Жүйеге кіру'), findsOneWidget);
    expect(find.text('Жаңа өтінім'), findsNothing);
    final fields = find.byType(TextFormField);
    await tester.enterText(fields.at(0), api);
    await tester.enterText(fields.at(1), 'test@example.invalid');
    await tester.enterText(fields.at(2), 'fixture');
    await tester.ensureVisible(find.text('Кіру'));
    await tester.tap(find.text('Кіру'));
    await tester.pumpAndSettle();
    expect(store.online, isTrue);
    expect(find.text('Алғашқы өтінімді қосыңыз.'), findsOneWidget);
    expect(find.text('Lenovo IdeaPad 5'), findsNothing);
    final reopened = RepairStore();
    addTearDown(reopened.dispose);
    await reopened.load();
    expect(reopened.preferredAddress, api);
    expect(reopened.online, isFalse);
  });

  testWidgets('Local sample data requires explicit demo selection',
      (tester) async {
    final store = RepairStore();
    addTearDown(store.dispose);
    await tester.pumpWidget(RepairApp(store: store, serverFirst: true));
    await tester.pumpAndSettle();
    await tester.drag(find.byType(ListView), const Offset(0, -280));
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('Демо режимін ашу'));
    await tester.tap(find.text('Демо режимін ашу'));
    await tester.pumpAndSettle();
    expect(find.text('Сервиске шолу'), findsOneWidget);
    expect(find.text('Демо режим'), findsOneWidget);
    expect(store.online, isFalse);
  });
}
