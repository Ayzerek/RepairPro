import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';

import 'design.dart';
import 'request.dart';
import 'store.dart';
import 'screens.dart';
import 'connection.dart';

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  runApp(const RepairApp());
}

class RepairApp extends StatefulWidget {
  const RepairApp({super.key, this.store, this.serverFirst = defaultApi != ''});
  final RepairStore? store;
  final bool serverFirst;
  @override
  State<RepairApp> createState() => _RepairAppState();
}

class _RepairAppState extends State<RepairApp> {
  late final store = widget.store ?? RepairStore();
  late Future<void> load = store.load();
  @override
  void dispose() {
    if (widget.store == null) store.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => MaterialApp(
        title: 'RepairPro',
        debugShowCheckedModeBanner: false,
        theme: repairTheme(),
        locale: const Locale('kk'),
        supportedLocales: const [Locale('kk')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        home: FutureBuilder<void>(
          future: load,
          builder: (context, snap) {
            if (snap.connectionState != ConnectionState.done)
              return const Scaffold(
                body: Center(child: CircularProgressIndicator()),
              );
            if (snap.hasError)
              return Scaffold(
                body: Center(
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      const Text('Сақталған өтінімдерді ашу мүмкін болмады.'),
                      TextButton(
                        onPressed: () => setState(() => load = store.load()),
                        child: const Text('Қайта ашу'),
                      ),
                    ],
                  ),
                ),
              );
            return HomeShell(store, serverFirst: widget.serverFirst);
          },
        ),
      );
}

class HomeShell extends StatefulWidget {
  const HomeShell(this.store, {super.key, required this.serverFirst});
  final RepairStore store;
  final bool serverFirst;
  @override
  State<HomeShell> createState() => _HomeShellState();
}

class _HomeShellState extends State<HomeShell> {
  bool demoSelected = false;
  @override
  void initState() {
    super.initState();
    widget.store.addListener(_resetDemoAfterLogin);
  }

  void _resetDemoAfterLogin() {
    if (store.online && demoSelected) {
      setState(() {
        demoSelected = false;
        tab = 0;
        query = '';
        filter = _RequestFilter.all;
      });
    }
  }

  @override
  void dispose() {
    widget.store.removeListener(_resetDemoAfterLogin);
    super.dispose();
  }

  int tab = 0;
  String query = '';
  RequestSort sort = RequestSort.newest;
  _RequestFilter filter = _RequestFilter.all;
  RepairStore get store => widget.store;
  void go(int i) => setState(() => tab = i);
  void showRequests(_RequestFilter selection) => setState(() {
        filter = selection;
        query = '';
        tab = 1;
      });

  void open(RepairRequest r) => Navigator.of(
        context,
      ).push(
          MaterialPageRoute<void>(builder: (_) => DetailsScreen(store, r.id)));
  void add() => Navigator.of(context)
      .push(MaterialPageRoute<void>(builder: (_) => FormScreen(store)));
  Future<void> refresh() async {
    try {
      await store.refresh();
      if (mounted) feedback(context, 'Өтінімдер жаңартылды.');
    } catch (e) {
      if (mounted)
        feedback(
          context,
          e is StoreError ? e.message : 'Өтінімдер жүктелмеді.',
        );
    }
  }

  @override
  Widget build(BuildContext context) => ListenableBuilder(
        listenable: store,
        builder: (context, _) {
          if (widget.serverFirst && !store.online && !demoSelected) {
            return Scaffold(
              appBar: AppBar(title: const Text('RepairPro')),
              body: ProfileScreen(store,
                  key: const ValueKey('server-login'),
                  initialLogin: true,
                  openDemo: () => setState(() {
                        demoSelected = true;
                        tab = 0;
                      })),
            );
          }
          final sorted = selectRequests(store.requests);
          final matches = selectRequests(sorted.where(filter.matches),
              query: query, sort: sort);
          return Scaffold(
            appBar: AppBar(
              toolbarHeight: 66,
              titleSpacing: 16,
              flexibleSpace: const DecoratedBox(
                  decoration: BoxDecoration(gradient: headerGradient)),
              title: const Row(children: [
                Mark(),
                SizedBox(width: 9),
                Flexible(
                    child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('RepairPro',
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: TextStyle(
                            color: Colors.white,
                            fontWeight: FontWeight.w800,
                            fontSize: 20,
                            height: 1.1,
                            letterSpacing: -.5)),
                    Text('Сервис орталығы',
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: TextStyle(
                            color: Color(0xFFBFCEE1),
                            fontSize: 11,
                            fontWeight: FontWeight.w500)),
                  ],
                )),
              ]),
              actions: [
                if (store.online && tab != 2)
                  IconButton(
                      tooltip: 'Тізімді жаңарту',
                      onPressed: store.busy ? null : refresh,
                      icon: const Icon(Icons.refresh_rounded, size: 21)),
                Padding(
                    padding: const EdgeInsets.only(right: 12),
                    child: TextButton.icon(
                      onPressed: () => go(2),
                      style: TextButton.styleFrom(
                          foregroundColor: Colors.white,
                          padding: const EdgeInsets.symmetric(horizontal: 6)),
                      icon: const Icon(Icons.account_circle_outlined,
                          size: 18, color: Color(0xFF93BFFF)),
                      label: Text(
                          store.online ? 'Клиент кабинеті' : 'Демо режим',
                          style: const TextStyle(fontSize: 12)),
                    )),
              ],
            ),
            body: switch (tab) {
              0 => PageBody(
                  key: const PageStorageKey('overview'),
                  children: [
                    Text(displayDate(DateTime.now()), style: meta),
                    const SizedBox(height: 5),
                    const Text('Сервиске шолу', style: headline),
                    const SizedBox(height: 16),
                    _Summary(sorted, showRequests),
                    const SizedBox(height: 12),
                    FilledButton.icon(
                      onPressed: add,
                      icon: const Icon(Icons.add),
                      label: const Text('Жаңа өтінім'),
                    ),
                    const SizedBox(height: 18),
                    Row(
                      children: [
                        const Expanded(
                          child: Text('Соңғы өтінімдер', style: sectionTitle),
                        ),
                        TextButton(
                          onPressed: () => showRequests(_RequestFilter.all),
                          child: const Text('Барлығы'),
                        ),
                      ],
                    ),
                    if (sorted.isEmpty)
                      const EmptyList('Алғашқы өтінімді қосыңыз.'),
                    for (final r in sorted.take(3))
                      RequestCard(r, () => open(r)),
                  ],
                ),
              1 => PageBody(
                  key: const PageStorageKey('requests'),
                  children: [
                    const Text('Өтінімдер', style: headline),
                    const SizedBox(height: 14),
                    TextFormField(
                      initialValue: query,
                      onChanged: (v) => setState(() => query = v),
                      decoration: const InputDecoration(
                        prefixIcon: Icon(Icons.search),
                        labelText: 'Құрылғы немесе өтінім нөмірі',
                      ),
                    ),
                    const SizedBox(height: 7),
                    Wrap(spacing: 6, runSpacing: 0, children: [
                      for (final choice in _RequestFilter.values)
                        ChoiceChip(
                          key: ValueKey('filter-${choice.name}'),
                          selected: filter == choice,
                          showCheckmark: false,
                          label: Text(choice.label),
                          labelPadding:
                              const EdgeInsets.symmetric(horizontal: 4),
                          padding: const EdgeInsets.symmetric(horizontal: 7),
                          labelStyle: TextStyle(
                              color: filter == choice
                                  ? const Color(0xFF17479B)
                                  : muted,
                              fontSize: 13,
                              fontWeight: filter == choice
                                  ? FontWeight.w700
                                  : FontWeight.w500),
                          backgroundColor: Colors.white,
                          selectedColor: const Color(0xFFDBEAFE),
                          shape: const StadiumBorder(),
                          side: BorderSide(
                              color: filter == choice
                                  ? const Color(0xFF99BCFF)
                                  : edge),
                          onSelected: (_) => setState(() => filter = choice),
                        ),
                    ]),
                    Row(
                      children: [
                        Expanded(
                          child: Text(
                            '${matches.length} өтінім',
                            style: meta,
                          ),
                        ),
                        PopupMenuButton<RequestSort>(
                          tooltip: 'Сұрыптау',
                          initialValue: sort,
                          onSelected: (v) => setState(() => sort = v),
                          itemBuilder: (_) => const [
                            PopupMenuItem(
                              value: RequestSort.newest,
                              child: Text('Жаңалары алдымен'),
                            ),
                            PopupMenuItem(
                              value: RequestSort.device,
                              child: Text('Атауы бойынша'),
                            ),
                          ],
                          child: Padding(
                            padding: const EdgeInsets.symmetric(vertical: 14),
                            child: Row(
                              children: [
                                const Icon(Icons.sort, size: 19),
                                const SizedBox(width: 6),
                                Text(
                                  sort == RequestSort.newest
                                      ? 'Жаңалары алдымен'
                                      : 'Атауы бойынша',
                                  style: meta,
                                ),
                              ],
                            ),
                          ),
                        ),
                      ],
                    ),
                    if (matches.isEmpty) const EmptyList('Өтінім табылмады.'),
                    for (final r in matches) RequestCard(r, () => open(r)),
                    OutlinedButton.icon(
                      onPressed: add,
                      icon: const Icon(Icons.add),
                      label: const Text('Жаңа өтінім'),
                    ),
                  ],
                ),
              _ => ProfileScreen(store),
            },
            bottomNavigationBar: NavigationBar(
              selectedIndex: tab,
              onDestinationSelected: go,
              destinations: const [
                NavigationDestination(
                  icon: Icon(Icons.dashboard_outlined),
                  label: 'Шолу',
                ),
                NavigationDestination(
                  icon: Icon(Icons.assignment_outlined),
                  label: 'Өтінімдер',
                ),
                NavigationDestination(
                  icon: Icon(Icons.person_outline),
                  label: 'Профиль',
                ),
              ],
            ),
          );
        },
      );
}

enum _RequestFilter {
  all('Барлығы'),
  active('Белсенді'),
  completed('Аяқталған');

  const _RequestFilter(this.label);
  final String label;
  bool matches(RepairRequest request) => switch (this) {
        _RequestFilter.all => true,
        _RequestFilter.active => !request.complete && !request.cancelled,
        _RequestFilter.completed => request.complete,
      };
}

class _Summary extends StatelessWidget {
  const _Summary(this.requests, this.openList);
  final List<RepairRequest> requests;
  final ValueChanged<_RequestFilter> openList;

  @override
  Widget build(BuildContext context) {
    final active = requests.where(_RequestFilter.active.matches).length;
    final completed = requests.where(_RequestFilter.completed.matches).length;
    final readyValue = requests
        .where((r) => r.displayStatus == 'Дайын')
        .fold<double>(0, (total, r) => total + r.price);
    final formatted = readyValue
        .round()
        .toString()
        .replaceAllMapped(RegExp(r'\B(?=(\d{3})+(?!\d))'), (_) => ' ');
    return Column(children: [
      Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Expanded(
            child: _CountCard(
                label: 'Белсенді',
                count: active,
                icon: Icons.history_rounded,
                colors: const [Color(0xFF2E6CD1), Color(0xFF1D4ED8)],
                onTap: () => openList(_RequestFilter.active))),
        const SizedBox(width: 10),
        Expanded(
            child: _CountCard(
                label: 'Аяқталған',
                count: completed,
                icon: Icons.check_circle_outline_rounded,
                colors: const [Color(0xFF098363), Color(0xFF047857)],
                onTap: () => openList(_RequestFilter.completed))),
      ]),
      const SizedBox(height: 10),
      DecoratedBox(
          decoration: BoxDecoration(
            borderRadius: BorderRadius.circular(16),
            gradient: const LinearGradient(
                begin: Alignment.topLeft,
                end: Alignment.bottomRight,
                colors: [Color(0xFF7846D7), Color(0xFF6D28D9)]),
          ),
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 13),
            child: Row(children: [
              const Icon(Icons.receipt_long_outlined,
                  color: Color(0xFFE5D7FF), size: 25),
              const SizedBox(width: 10),
              const Expanded(
                  flex: 3,
                  child: Text('Дайын жөндеулердің құны',
                      style: TextStyle(
                          color: Colors.white,
                          fontWeight: FontWeight.w600,
                          fontSize: 13,
                          height: 1.2))),
              const SizedBox(width: 8),
              Flexible(
                  flex: 2,
                  child: FittedBox(
                      fit: BoxFit.scaleDown,
                      child: Text('$formatted тг',
                          style: const TextStyle(
                              color: Colors.white,
                              fontWeight: FontWeight.w800,
                              fontSize: 22,
                              letterSpacing: -.5)))),
            ]),
          )),
    ]);
  }
}

class _CountCard extends StatelessWidget {
  const _CountCard(
      {required this.label,
      required this.count,
      required this.icon,
      required this.colors,
      required this.onTap});
  final String label;
  final int count;
  final IconData icon;
  final List<Color> colors;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final radius = BorderRadius.circular(16);
    return Material(
      color: colors.last,
      borderRadius: radius,
      clipBehavior: Clip.antiAlias,
      child: Ink(
        decoration: BoxDecoration(
            gradient: LinearGradient(
                begin: Alignment.topLeft,
                end: Alignment.bottomRight,
                colors: colors)),
        child: InkWell(
            onTap: onTap,
            child: Padding(
              padding: const EdgeInsets.fromLTRB(14, 12, 12, 13),
              child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(children: [
                      Expanded(
                          child: Text(label,
                              style: const TextStyle(
                                  color: Colors.white,
                                  fontWeight: FontWeight.w600,
                                  fontSize: 13,
                                  height: 1.15))),
                      const SizedBox(width: 3),
                      Icon(icon, color: const Color(0xE6FFFFFF), size: 19),
                    ]),
                    const SizedBox(height: 7),
                    Text('$count',
                        style: const TextStyle(
                            color: Colors.white,
                            fontSize: 32,
                            height: 1.08,
                            fontWeight: FontWeight.w800,
                            letterSpacing: -.8)),
                  ]),
            )),
      ),
    );
  }
}
