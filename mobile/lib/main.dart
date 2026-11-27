import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';

import 'design.dart';
import 'request.dart';
import 'store.dart';
import 'screens.dart';

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  runApp(const RepairApp());
}

class RepairApp extends StatefulWidget {
  const RepairApp({super.key, this.store});
  final RepairStore? store;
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
        return HomeShell(store);
      },
    ),
  );
}

class HomeShell extends StatefulWidget {
  const HomeShell(this.store, {super.key});
  final RepairStore store;
  @override
  State<HomeShell> createState() => _HomeShellState();
}

class _HomeShellState extends State<HomeShell> {
  int tab = 0;
  String query = '';
  RequestSort sort = RequestSort.newest;
  RepairStore get store => widget.store;
  void go(int i) => setState(() => tab = i);
  void open(RepairRequest r) => Navigator.of(
    context,
  ).push(MaterialPageRoute<void>(builder: (_) => DetailsScreen(store, r.id)));
  void add() =>
      Navigator.of(context)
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
      final sorted = selectRequests(store.requests);
      return Scaffold(
        appBar: AppBar(
          titleSpacing: 20,
          title: const Row(
            children: [
              Mark(),
              SizedBox(width: 8),
              Text(
                'RepairPro',
                style: TextStyle(
                  fontWeight: FontWeight.w800,
                  fontSize: 21,
                  letterSpacing: -.7,
                ),
              ),
            ],
          ),
          actions: [
            if (store.online && tab != 2)
              IconButton(
                tooltip: 'Тізімді жаңарту',
                onPressed: store.busy ? null : refresh,
                icon: const Icon(Icons.refresh),
              ),
            Padding(
              padding: const EdgeInsets.only(right: 20),
              child: Text(
                store.online ? 'Клиент кабинеті' : 'Демо режим',
                style: meta,
              ),
            ),
          ],
        ),
        body: switch (tab) {
          0 => PageBody(
            children: [
              Text(displayDate(DateTime.now()), style: meta),
              const SizedBox(height: 5),
              const Text('Сервиске шолу', style: headline),
              const SizedBox(height: 20),
              _Summary(sorted),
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
                    onPressed: () => go(1),
                    child: const Text('Барлығы'),
                  ),
                ],
              ),
              if (sorted.isEmpty) const EmptyList('Алғашқы өтінімді қосыңыз.'),
              for (final r in sorted.take(3)) RequestCard(r, () => open(r)),
            ],
          ),
          1 => PageBody(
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
              Row(
                children: [
                  Expanded(
                    child: Text(
                      '${selectRequests(sorted, query: query).length} өтінім',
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
              if (selectRequests(sorted, query: query).isEmpty)
                const EmptyList('Өтінім табылмады.'),
              for (final r in selectRequests(sorted, query: query, sort: sort))
                RequestCard(r, () => open(r)),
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

class _Summary extends StatelessWidget {
  const _Summary(this.requests);
  final List<RepairRequest> requests;
  @override
  Widget build(BuildContext context) {
    final ready = requests.where((r) => r.complete).length;
    return Container(
      clipBehavior: Clip.antiAlias,
      decoration: BoxDecoration(
        color: ink,
        borderRadius: BorderRadius.circular(21),
      ),
      child: Stack(
        children: [
          Positioned(
            right: -20,
            top: -9,
            child: Transform.rotate(
              angle: -.17,
              child: const Icon(
                Icons.precision_manufacturing_outlined,
                size: 136,
                color: Color(0xFF315354),
              ),
            ),
          ),
          Padding(
            padding: const EdgeInsets.all(20),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Text(
                  'Белсенді өтінімдер',
                  style: TextStyle(
                    color: Colors.white,
                    fontSize: 15,
                    fontWeight: FontWeight.w600,
                  ),
                ),
                Text(
                  '${requests.length - ready}',
                  style: const TextStyle(
                    fontSize: 55,
                    height: 1.14,
                    fontWeight: FontWeight.w700,
                    color: mint,
                  ),
                ),
                const SizedBox(height: 10),
                const Divider(height: 1, color: Color(0xFF486365)),
                const SizedBox(height: 10),
                Text(
                  'Дайын немесе берілген: $ready',
                  style: const TextStyle(color: Colors.white, fontSize: 13),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
