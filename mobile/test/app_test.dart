import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:repairpro_mobile/main.dart';
import 'package:repairpro_mobile/request.dart';
import 'package:repairpro_mobile/store.dart';
import 'package:shared_preferences_platform_interface/in_memory_shared_preferences_async.dart';
import 'package:shared_preferences_platform_interface/shared_preferences_async_platform_interface.dart';

Future<RepairStore> startApp(WidgetTester tester, {http.Client? client}) async {
  tester.view.devicePixelRatio = 1;
  tester.view.physicalSize = const Size(430, 900);
  addTearDown(tester.view.resetDevicePixelRatio);
  addTearDown(tester.view.resetPhysicalSize);
  final store = RepairStore(client: client);
  addTearDown(store.dispose);
  await tester.pumpWidget(RepairApp(store: store));
  await tester.pumpAndSettle();
  return store;
}

Future<void> press(WidgetTester tester, Finder target) async {
  await tester.ensureVisible(target);
  await tester.tap(target);
  await tester.pumpAndSettle();
}

Future<void> tapText(WidgetTester tester, String label) =>
    press(tester, find.text(label));

Future<void> chooseDate(WidgetTester tester) async {
  await tapText(tester, 'Күнді таңдаңыз');
  expect(find.byType(DatePickerDialog), findsOneWidget);
  await tapText(tester, 'Таңдау');
}

Future<void> fillForm(
    WidgetTester tester, String device, String problem) async {
  final fields = find.byType(TextFormField);
  await tester.enterText(fields.at(0), device);
  await tester.enterText(fields.at(1), problem);
  await chooseDate(tester);
}

void main() {
  setUp(() {
    SharedPreferencesAsyncPlatform.instance =
        InMemorySharedPreferencesAsync.empty();
  });

  testWidgets('TC01 · launch opens the demo overview with seeded records',
      (tester) async {
    await startApp(tester);
    expect(find.text('Сервиске шолу'), findsOneWidget);
    expect(find.text('Демо режим'), findsOneWidget);
    expect(find.text('Lenovo IdeaPad 5'), findsOneWidget);
    expect(find.text('Белсенді'), findsOneWidget);
    expect(find.text('Аяқталған'), findsOneWidget);
    expect(find.text('2'), findsOneWidget);
    expect(find.text('1'), findsOneWidget);
    expect(find.text('9 500 тг'), findsOneWidget);
  });

  testWidgets('TC11 · dashboard filters combine with search at phone width',
      (tester) async {
    await startApp(tester);
    tester.view.physicalSize = const Size(320, 620);
    await tester.pumpAndSettle();
    await tapText(tester, 'Аяқталған');
    expect(find.text('1 өтінім'), findsOneWidget);
    expect(find.text('Canon PIXMA G3411'), findsOneWidget);
    expect(find.text('Lenovo IdeaPad 5'), findsNothing);
    await tester.enterText(find.byType(TextFormField), 'Lenovo');
    await tester.pumpAndSettle();
    expect(find.text('Өтінім табылмады.'), findsOneWidget);
    await press(tester, find.byKey(const ValueKey('filter-active')));
    expect(find.text('Lenovo IdeaPad 5'), findsOneWidget);
    expect(find.text('Canon PIXMA G3411'), findsNothing);
    await tester.enterText(find.byType(TextFormField), '');
    await tester.pumpAndSettle();
    expect(find.text('2 өтінім'), findsOneWidget);
    await press(tester, find.byKey(const ValueKey('filter-all')));
    expect(find.text('3 өтінім'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('TC02 · enter device, description and choose the arrival date',
      (tester) async {
    await startApp(tester);
    await tapText(tester, 'Жаңа өтінім');
    await fillForm(tester, 'Acer Swift', 'Батареясы зарядталмайды.');
    expect(find.text('Acer Swift'), findsOneWidget);
    expect(find.text('Батареясы зарядталмайды.'), findsOneWidget);
    expect(find.text(displayDate(DateTime.now())), findsOneWidget);
  });

  testWidgets('TC03 · empty submit shows three errors and writes nothing',
      (tester) async {
    final store = await startApp(tester);
    await tapText(tester, 'Жаңа өтінім');
    await tapText(tester, 'Сақтау');
    expect(
        find.text('Құрылғы атауы 2–150 таңбадан тұруы керек.'), findsOneWidget);
    expect(find.text('Ақауды 5–1000 таңбамен сипаттаңыз.'), findsOneWidget);
    expect(find.text('Әкелу күнін таңдаңыз.'), findsOneWidget);
    expect(store.requests.length, 3);
  });

  testWidgets('TC04 · save a valid request and open the new list entry',
      (tester) async {
    await startApp(tester);
    await tapText(tester, 'Жаңа өтінім');
    await fillForm(tester, 'Acer Swift', 'Экран қосылмайды.');
    await tapText(tester, 'Сақтау');
    expect(find.text('Сервиске шолу'), findsOneWidget);
    await tapText(tester, 'Барлығы');
    expect(find.text('RP-0104'), findsOneWidget);
    await tapText(tester, 'Acer Swift');
    expect(find.text('Экран қосылмайды.'), findsOneWidget);
    expect(find.text('Жаңа'), findsOneWidget);
  });

  testWidgets('TC05 · cancellation keeps a request and confirmation deletes it',
      (tester) async {
    final store = await startApp(tester);
    await tapText(tester, 'Lenovo IdeaPad 5');
    await tapText(tester, 'Өтінімді өшіру');
    await tapText(tester, 'Бас тарту');
    expect(find.text('Өтінім карточкасы'), findsOneWidget);
    expect(store.requests.length, 3);
    await tapText(tester, 'Өтінімді өшіру');
    await press(
        tester,
        find.descendant(
            of: find.byType(AlertDialog), matching: find.text('Өшіру')));
    expect(find.text('Сервиске шолу'), findsOneWidget);
    expect(find.text('Lenovo IdeaPad 5'), findsNothing);
    expect(store.requests.map((r) => r.id), unorderedEquals([101, 102]));
  });

  testWidgets('TC06 · edit a new request and preserve its identifier',
      (tester) async {
    final store = await startApp(tester);
    await tapText(tester, 'Lenovo IdeaPad 5');
    await tapText(tester, 'Өңдеу');
    await tester.enterText(
        find.byType(TextFormField).at(1), 'Батареяны ауыстыру қажет.');
    await tapText(tester, 'Сақтау');
    expect(find.text('Батареяны ауыстыру қажет.'), findsOneWidget);
    expect(find.text('RP-0103'), findsOneWidget);
    expect(store.requests.length, 3);
  });

  testWidgets('TC07 · search by device and ID, empty state, alphabetical sort',
      (tester) async {
    await startApp(tester);
    await tapText(tester, 'Барлығы');
    final search = find.byType(TextFormField);
    await tester.enterText(search, ' SAMSUNG ');
    await tester.pumpAndSettle();
    expect(find.text('Samsung Galaxy A54'), findsOneWidget);
    expect(find.text('Lenovo IdeaPad 5'), findsNothing);
    await tester.enterText(search, 'rp-0101');
    await tester.pumpAndSettle();
    expect(find.text('Canon PIXMA G3411'), findsOneWidget);
    expect(find.text('Samsung Galaxy A54'), findsNothing);
    await tester.enterText(search, 'ZZ000');
    await tester.pumpAndSettle();
    expect(find.text('Өтінім табылмады.'), findsOneWidget);
    await tester.enterText(search, '');
    await tester.pumpAndSettle();
    await tapText(tester, 'Жаңалары алдымен');
    await tapText(tester, 'Атауы бойынша');
    final canon = tester.getTopLeft(find.text('Canon PIXMA G3411')).dy;
    final lenovo = tester.getTopLeft(find.text('Lenovo IdeaPad 5')).dy;
    final samsung = tester.getTopLeft(find.text('Samsung Galaxy A54')).dy;
    expect(canon, lessThan(lenovo));
    expect(lenovo, lessThan(samsung));
  });

  testWidgets(
      'TC08 · list, read-only ticket, back, profile and overview navigation',
      (tester) async {
    await startApp(tester);
    await press(tester, find.byIcon(Icons.assignment_outlined));
    await tapText(tester, 'Samsung Galaxy A54');
    expect(find.text('Өтінім карточкасы'), findsOneWidget);
    expect(find.text('Өңдеу'), findsNothing);
    expect(find.text('Өтінімді өшіру'), findsNothing);
    await press(tester, find.byType(BackButton));
    expect(find.text('Құрылғы немесе өтінім нөмірі'), findsOneWidget);
    await press(tester, find.byIcon(Icons.person_outline));
    expect(find.text('Демо клиент'), findsOneWidget);
    await press(tester, find.byIcon(Icons.dashboard_outlined));
    expect(find.text('Сервиске шолу'), findsOneWidget);
  });

  testWidgets('TC09 · a new app and store restore the previously saved request',
      (tester) async {
    await startApp(tester);
    await tapText(tester, 'Жаңа өтінім');
    await fillForm(tester, 'Epson L3250', 'Қағазды тарта алмайды.');
    await tapText(tester, 'Сақтау');
    await tester.pumpWidget(const SizedBox.shrink());
    final reopened = await startApp(tester);
    expect(find.text('Epson L3250'), findsOneWidget);
    expect(reopened.requests.singleWhere((r) => r.id == 104).problem,
        'Қағазды тарта алмайды.');
    expect(reopened.requests.length, 4);
  });

  testWidgets(
      'TC10 · offline login, masked password and functional demo without network',
      (tester) async {
    var calls = 0;
    final store = await startApp(tester, client: MockClient((request) async {
      calls++;
      throw http.ClientException('offline', request.url);
    }));
    await press(tester, find.byIcon(Icons.person_outline));
    await tapText(tester, 'Клиент кабинетіне кіру');
    await tapText(tester, 'Кіру');
    expect(find.text('API мекенжайын енгізіңіз (HTTPS).'), findsOneWidget);
    expect(find.text('Пошта мекенжайын тексеріңіз.'), findsOneWidget);
    expect(find.text('Құпиясөзді енгізіңіз.'), findsOneWidget);
    expect(calls, 0);
    final fields = find.byType(TextFormField);
    await tester.enterText(
        fields.at(0), 'https://repair.example/mobile_api.php');
    await tester.enterText(fields.at(1), 'client@example.invalid');
    await tester.enterText(fields.at(2), 'fixture-password');
    expect(
        tester
            .widget<EditableText>(find.byType(EditableText).at(2))
            .obscureText,
        isTrue);
    await tapText(tester, 'Кіру');
    expect(find.textContaining('Серверге қосыла алмадық.'), findsOneWidget);
    expect(store.online, isFalse);
    await tapText(tester, 'Бас тарту');
    await press(tester, find.byIcon(Icons.dashboard_outlined));
    await tapText(tester, 'Жаңа өтінім');
    await fillForm(tester, 'Офлайн құрылғы', 'Сынақ сипаттамасы.');
    await tapText(tester, 'Сақтау');
    expect(find.text('Офлайн құрылғы'), findsOneWidget);
    expect(calls, 1);
  });
}
