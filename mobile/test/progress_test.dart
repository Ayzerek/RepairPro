import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:repairpro_mobile/design.dart';
import 'package:repairpro_mobile/request.dart';
import 'package:repairpro_mobile/screens.dart';
import 'package:repairpro_mobile/store.dart';
import 'package:shared_preferences_platform_interface/in_memory_shared_preferences_async.dart';
import 'package:shared_preferences_platform_interface/shared_preferences_async_platform_interface.dart';

RepairRequest ticket(String status) => RepairRequest(
      id: 7,
      device: 'Ноутбук',
      problem: 'Қуат түймесі бұзылған.',
      status: status,
      created: DateTime(2026),
    );

Future<RepairStore> storeWith(RepairRequest record) async {
  SharedPreferencesAsyncPlatform.instance =
      InMemorySharedPreferencesAsync.withData({
    RepairStore.storageKey: jsonEncode({
      'last_id': record.id,
      'requests': [record.toJson()]
    }),
  });
  final store = RepairStore();
  await store.load();
  addTearDown(store.dispose);
  return store;
}

void main() {
  test('client and administrator statuses map to the same five-step workflow',
      () {
    for (final pair in {
      'Жаңа': RepairStage.order,
      'Алып келуді күтуде': RepairStage.arrival,
      'Диагностика': RepairStage.diagnosis,
      'Диагностика жасалды': RepairStage.diagnosis,
      'Жөнделуде': RepairStage.repair,
      'Орындалуда': RepairStage.repair,
      'Тексерілуде': RepairStage.repair,
      'Дайын': RepairStage.ready,
      'Клиентке берілді': RepairStage.ready,
    }.entries) {
      expect(ticket(pair.key).stage, pair.value, reason: pair.key);
    }
    expect(ticket('Күші жойылды').stage, isNull);
    expect(ticket('Күші жойылды').cancelled, isTrue);
    expect(ticket('Жеткізушіні күтуде').stage, isNull);
  });

  test(
      'all original malformed PHP literals get readable labels without granting edits',
      () {
    const pairs = {
      'Р–Р°ТЈР°': 'Жаңа',
      'РђР»С‹Рї РєРµР»СѓРґС– РєТЇС‚СѓРґРµ': 'Алып келуді күтуде',
      'Р”РёР°РіРЅРѕСЃС‚РёРєР° Р¶Р°СЃР°Р»РґС‹': 'Диагностика жасалды',
      'Р–У©РЅРґРµР»СѓРґРµ': 'Жөнделуде',
      'РћСЂС‹РЅРґР°Р»СѓРґР°': 'Орындалуда',
      'Р”Р°Р№С‹РЅ': 'Дайын',
    };
    for (final pair in pairs.entries) {
      final item = ticket(pair.key);
      expect(item.displayStatus, pair.value);
      expect(item.stage, ticket(pair.value).stage);
      expect(item.complete, ticket(pair.value).complete);
      expect(item.editable, isFalse);
    }
  });

  testWidgets(
      'repair tracker distinguishes completed, current and future stages',
      (tester) async {
    final store = await storeWith(ticket('Тексерілуде'));
    await tester.pumpWidget(
        MaterialApp(theme: repairTheme(), home: DetailsScreen(store, 7)));
    final labels = tester
        .widgetList<Semantics>(find.byType(Semantics))
        .map((semantics) => semantics.properties.label)
        .whereType<String>();
    expect(
        labels,
        containsAll([
          '1-кезең. Тапсырыс. Аяқталды',
          '2-кезең. Алып келу. Аяқталды',
          '3-кезең. Диагностика. Аяқталды',
          '4-кезең. Жөндеу. Қазіргі кезең',
          '5-кезең. Дайын. Кезекте',
        ]));
  });

  for (final sample in {
    'Жойылды': 'Өтінімнің күші жойылды.',
    'Жеткізушіні күтуде': 'Бұл мәртебеге жөндеу кезеңі белгіленбеген.',
  }.entries) {
    testWidgets(
        'actual status is preserved when no stage applies: ${sample.key}',
        (tester) async {
      final store = await storeWith(ticket(sample.key));
      await tester.pumpWidget(
          MaterialApp(theme: repairTheme(), home: DetailsScreen(store, 7)));
      expect(find.text(sample.key), findsOneWidget);
      expect(find.text(sample.value), findsOneWidget);
      expect(find.text('Диагностика'), findsNothing);
    });
  }

  testWidgets(
      '320px portrait allows scrolling to edit and login controls with readable labels',
      (tester) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(320, 620);
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    final store = await storeWith(ticket('Жаңа'));
    await tester.pumpWidget(
        MaterialApp(theme: repairTheme(), home: DetailsScreen(store, 7)));
    await tester.scrollUntilVisible(find.text('Өңдеу'), 180);
    await tester.tap(find.text('Өңдеу'));
    await tester.pumpAndSettle();
    expect(find.text('Өтінімді өңдеу'), findsOneWidget);
    await tester.scrollUntilVisible(find.text('Сақтау'), 100,
        scrollable: find.byType(Scrollable).first);
    expect(find.text('Сақтау').hitTestable(), findsOneWidget);
    await tester.pumpWidget(const SizedBox.shrink());
    await tester.pumpWidget(MaterialApp(
        theme: repairTheme(), home: Scaffold(body: ProfileScreen(store))));
    await tester.pumpAndSettle();
    await tester.scrollUntilVisible(find.text('Клиент кабинетіне кіру'), 100);
    await tester.tap(find.text('Клиент кабинетіне кіру'));
    await tester.pumpAndSettle();
    final field = find.byType(TextFormField).first;
    final theme = Theme.of(tester.element(field)).inputDecorationTheme;
    final contrast = (theme.labelStyle!.color!.computeLuminance() + .05) /
        (theme.fillColor!.computeLuminance() + .05);
    expect(contrast, greaterThan(4.5));
    await tester.scrollUntilVisible(find.text('Кіру'), 90,
        scrollable: find.byType(Scrollable).first);
    await tester.tap(find.text('Кіру'));
    await tester.pumpAndSettle();
    expect(find.text('Құпиясөзді енгізіңіз.'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });
}
