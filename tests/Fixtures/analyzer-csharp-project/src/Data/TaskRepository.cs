using System.Collections.Generic;
using TaskBoard.Models;

namespace TaskBoard.Data;

public class TaskRepository : ITaskRepository
{
    private readonly List<TaskItem> items = new();

    public TaskItem Find(int id) => items.Find(item => item.Id == id);

    public void Add(TaskItem item) => items.Add(item);
}
